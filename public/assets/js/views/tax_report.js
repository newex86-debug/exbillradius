/**
 * VizBill — Laporan PPN, BHP Telekomunikasi & Kontribusi USO / KPU
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=12.64';

let _taxTab = 'summary'; // 'summary' | 'ppn_detail' | 'bhp_uso' | 'settings'
let _taxFilters = {
  scope: 'month',
  period: new Date().toISOString().slice(0, 7),
  year: String(new Date().getFullYear()),
  quarter: String(Math.ceil((new Date().getMonth() + 1) / 3)),
  date_from: '',
  date_to: '',
  basis: '',
  pop_filter: 'all',
  q: '',
};
let _taxInvPage = 1;
let _taxCache = null;

function buildTaxQueryUrl(base, extra = {}) {
  const sp = new URLSearchParams({
    scope: _taxFilters.scope,
    period: _taxFilters.period,
    year: _taxFilters.year,
    quarter: _taxFilters.quarter,
    date_from: _taxFilters.date_from,
    date_to: _taxFilters.date_to,
    basis: _taxFilters.basis,
    pop_filter: _taxFilters.pop_filter,
    q: _taxFilters.q,
    ...extra,
  });
  if (window.App?.state?.selectedPopId) {
    sp.set('pop_id', String(window.App.state.selectedPopId));
  }
  return base + sp.toString();
}

function renderAnnualTaxSvg(series) {
  if (!series || !series.length) {
    return '<div class="text-muted text-center" style="padding:36px 12px;">Belum ada data tahunan.</div>';
  }
  const maxVal = Math.max(100000, ...series.map(m => Math.max(Number(m.total_tax_due || 0), Number(m.total_paid || 0))));
  const w = 680;
  const h = 172;
  const padL = 10;
  const padB = 26;
  const ch = h - padB - 14;
  const slotW = (w - padL * 2) / series.length;

  const bars = series.map((m, i) => {
    const x = padL + i * slotW + 6;
    const bw = Math.max(18, slotW - 14);
    const half = Math.floor((bw - 3) / 2);
    const dueH = Math.round((Number(m.total_tax_due || 0) / maxVal) * ch);
    const paidH = Math.round((Number(m.total_paid || 0) / maxVal) * ch);
    return `
      <g style="cursor:pointer;" onclick="Views.jumpTaxMonth('${escJs(m.ym)}')">
        <title>${esc(m.ym)} • Kewajiban (PPN+BHP+USO): ${fmtRp(m.total_tax_due)} | Sudah Setor: ${fmtRp(m.total_paid)}</title>
        <rect x="${x}" y="${14 + ch - dueH}" width="${half}" height="${Math.max(2, dueH)}" rx="3" fill="#4f46e5"></rect>
        <rect x="${x + half + 3}" y="${14 + ch - paidH}" width="${half}" height="${Math.max(2, paidH)}" rx="3" fill="#059669"></rect>
        <text x="${x + bw / 2}" y="${h - 8}" text-anchor="middle" font-size="10" fill="#64748b" font-family="JetBrains Mono, monospace">${esc(m.label)}</text>
      </g>
    `;
  }).join('');

  return `
    <div style="overflow-x:auto;">
      <svg viewBox="0 0 ${w} ${h}" style="width:100%;min-width:520px;height:185px;display:block;">
        <line x1="8" y1="${14 + ch}" x2="${w - 8}" y2="${14 + ch}" stroke="#e2e8f0" stroke-width="1"/>
        ${bars}
      </svg>
    </div>
    <div style="display:flex;gap:16px;justify-content:center;font-size:11px;color:var(--text-muted);margin-top:4px;">
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#4f46e5;margin-right:4px;"></span>Total Kewajiban (PPN + BHP + USO)</span>
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#059669;margin-right:4px;"></span>Sudah Disetor (NTPN / Simfoni)</span>
    </div>
  `;
}

export async function tax_report(el) {
  const res = await api('tax_report', { params: _taxFilters });
  const d = res.data || {};
  _taxCache = d;

  const cfg = d.config || {};
  const win = d.window || {};
  const s = d.summary || {};
  const invRows = d.invoice_rows || [];
  const entries = d.entries || [];
  const series = d.monthly_series || [];
  const pops = d.pops || [];
  const basis = d.basis || cfg.bhp_basis || 'cash';

  const masukanEntries = entries.filter(e => e.entry_type === 'ppn_masukan');
  const dedEntries = entries.filter(e => e.entry_type === 'bhp_deduction');
  const payEntries = entries.filter(e => String(e.entry_type || '').startsWith('payment_'));

  const pageSize = 20;
  const totalInvPages = Math.max(1, Math.ceil(invRows.length / pageSize));
  if (_taxInvPage > totalInvPages) _taxInvPage = totalInvPages;
  if (_taxInvPage < 1) _taxInvPage = 1;
  const invSlice = invRows.slice((_taxInvPage - 1) * pageSize, _taxInvPage * pageSize);

  const curYr = Number(new Date().getFullYear());
  const yearOpts = [curYr + 1, curYr, curYr - 1, curYr - 2];

  const entryLabel = (t) => ({
    ppn_masukan: '<span class="badge badge-info">PPN Masukan</span>',
    bhp_deduction: '<span class="badge badge-gold">Pengurang BHP/USO</span>',
    payment_ppn: '<span class="badge badge-success">Setor PPN</span>',
    payment_bhp: '<span class="badge badge-success">Setor BHP</span>',
    payment_uso: '<span class="badge badge-success">Setor USO</span>',
  }[t] || esc(t));

  let tabContent = '';

  if (_taxTab === 'summary') {
    tabContent = `
      <div class="grid-2" style="gap:14px;align-items:start;">
        <!-- KERTAS KERJA PERHITUNGAN -->
        <div class="card" style="padding:16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <div>
              <b style="font-size:14.5px;">🧮 Kertas Kerja PPN, BHP (${cfg.bhp_rate}%) &amp; USO (${cfg.uso_rate}%)</b>
              <div class="text-muted" style="font-size:11.5px;">${esc(win.label || '')} • Basis: <b>${basis === 'accrual' ? 'Accrual (Saat Invoice Terbit)' : 'Cash (Dana Lunas Diterima)'}</b></div>
            </div>
            <span class="badge badge-info mono">${cfg.ppn_dpp_mode === 'dpp_nilai_lain' ? `PMK 131/2024 (${cfg.effective_ppn_rate}%)` : `PPN ${cfg.ppn_rate}%`}</span>
          </div>

          <div style="padding:12px 14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12.5px;margin-bottom:12px;">
            <div style="font-weight:800;color:var(--accent);margin-bottom:6px;">A. Rekonsiliasi PPN (Pajak Pertambahan Nilai)</div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>DPP Pendapatan Pelanggan (${s.cust_count || 0} trx)</span><b class="mono">${fmtRp(s.cust_dpp || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>DPP Penjualan Voucher Hotspot (${cfg.ppn_voucher_included ? 'Ekstrak Include PPN' : 'Non-PPN'})</span><b class="mono">${fmtRp(s.voucher_dpp || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>(+) PPN Keluaran (Pelanggan ${fmtRp(s.cust_ppn)} + Voucher ${fmtRp(s.voucher_ppn)})</span><b class="mono" style="color:var(--rose);">+${fmtRp(s.ppn_keluaran || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:6px;"><span>(-) Kredit PPN Masukan (${masukanEntries.length} Faktur Pajak Vendor PKP)</span><b class="mono" style="color:var(--emerald);">-${fmtRp(s.ppn_masukan || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;padding-top:6px;border-top:1px dashed var(--border);font-weight:800;">
              <span>(=) ${Number(s.ppn_net_due || 0) >= 0 ? 'PPN Kurang Bayar (Setor DJP)' : 'PPN Lebih Bayar (Kompensasi)'}</span>
              <span class="mono" style="color:${Number(s.ppn_net_due || 0) >= 0 ? 'var(--accent)' : 'var(--emerald)'};">${fmtRp(Math.abs(Number(s.ppn_net_due || 0)))}</span>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:11.5px;color:var(--text-muted);margin-top:4px;">
              <span>Sudah disetor: ${fmtRp(s.ppn_paid || 0)}</span>
              <span>Sisa wajib setor PPN: <b class="mono" style="color:var(--rose);">${fmtRp(s.ppn_unpaid || 0)}</b></span>
            </div>
          </div>

          <div style="padding:12px 14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12.5px;">
            <div style="font-weight:800;color:var(--emerald);margin-bottom:6px;">B. Perhitungan BHP Telekomunikasi &amp; Kontribusi USO (Komdigi / BAKTI)</div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>Pendapatan Usaha Telekomunikasi (DPP Sebelum PPN)</span><b class="mono">${fmtRp(s.telekom_gross_dpp || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>(-) Faktor Pengurang Resmi (Interkoneksi / NAP Upstream)</span><b class="mono" style="color:var(--emerald);">-${fmtRp(s.bhp_deductions || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:6px;padding-bottom:6px;border-bottom:1px dashed var(--border);"><span>(=) <b>Dasar Pengenaan BHP &amp; USO</b></span><b class="mono">${fmtRp(s.bhp_uso_base || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>1. BHP Telekomunikasi (${cfg.bhp_rate}% × Dasar) • Setor: ${fmtRp(s.bhp_paid || 0)}</span><b class="mono">${fmtRp(s.bhp_due || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:6px;"><span>2. Kontribusi USO / KPU (${cfg.uso_rate}% × Dasar) • Setor: ${fmtRp(s.uso_paid || 0)}</span><b class="mono">${fmtRp(s.uso_due || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;padding-top:6px;border-top:1px dashed var(--border);font-weight:800;">
              <span>(=) Total BHP + USO (PNBP Komdigi)</span>
              <span class="mono" style="color:var(--emerald);">${fmtRp(s.total_pnbp_due || 0)}</span>
            </div>
          </div>

          ${Number(s.cust_non_ppn_dpp || 0) > 0 ? `
          <div style="margin-top:10px;padding:9px 12px;border-radius:10px;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.35);font-size:11.5px;color:#b45309;">
            💡 Terdapat <b>${fmtRp(s.cust_non_ppn_dpp)}</b> omzet pelanggan dengan status <b>Non-PPN</b> (paket belum diaktifkan Include/Exclude PPN). Omzet tersebut tetap masuk dasar <b>BHP &amp; USO</b> sesuai regulasi PNBP.
          </div>` : ''}
        </div>

        <!-- GRAFIK TREN 12 BULAN -->
        <div class="card" style="padding:16px;">
          <div style="margin-bottom:8px;">
            <b style="font-size:14.5px;">📈 Tren Kewajiban Pajak &amp; PNBP Tahun ${esc(win.year || '')}</b>
            <div class="text-muted" style="font-size:11.5px;">Klik salah satu batang bulan di grafik atau baris tabel untuk membuka rincian bulan tersebut.</div>
          </div>
          ${renderAnnualTaxSvg(series)}
        </div>
      </div>

      <!-- TABEL REKAP 12 BULAN -->
      <div class="card" style="padding:14px 16px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
          <div>
            <b style="font-size:14px;">📅 Rekapitulasi Tahunan ${esc(win.year || '')} (Januari – Desember)</b>
            <div class="text-muted" style="font-size:11.5px;">Siap pakai untuk pelaporan SPT Masa PPN DJP &amp; Laporan Keuangan Tahunan BHP/USO Komdigi.</div>
          </div>
          <span class="mono text-muted" style="font-size:11px;">NPWP: <b>${esc(cfg.isp_npwp || 'Belum diisi')}</b></span>
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>PERIODE</th>
                <th class="text-right">DASAR BHP/USO (DPP)</th>
                <th class="text-right">PPN KELUARAN</th>
                <th class="text-right">PPN MASUKAN</th>
                <th class="text-right">PPN KURANG BAYAR</th>
                <th class="text-right">BHP (${cfg.bhp_rate}%)</th>
                <th class="text-right">USO (${cfg.uso_rate}%)</th>
                <th class="text-right">SUDAH DISETOR</th>
              </tr>
            </thead>
            <tbody>
              ${series.map(m => `
                <tr style="cursor:pointer;${m.ym === win.period && win.scope === 'month' ? 'background:rgba(79,70,229,0.06);' : ''}" onclick="Views.jumpTaxMonth('${escJs(m.ym)}')">
                  <td class="mono" style="font-weight:700;">${esc(m.ym)} (${esc(m.label)})</td>
                  <td class="text-right mono">${fmtRp(m.bhp_base)}</td>
                  <td class="text-right mono">${fmtRp(m.ppn_keluaran)}</td>
                  <td class="text-right mono" style="color:var(--emerald);">${fmtRp(m.ppn_masukan)}</td>
                  <td class="text-right mono" style="font-weight:700;color:var(--accent);">${fmtRp(m.ppn_net_due)}</td>
                  <td class="text-right mono">${fmtRp(m.bhp_due)}</td>
                  <td class="text-right mono">${fmtRp(m.uso_due)}</td>
                  <td class="text-right mono" style="font-weight:700;color:var(--emerald);">${fmtRp(m.total_paid)}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>
    `;
  } else if (_taxTab === 'ppn_detail') {
    tabContent = `
      <div class="grid-2" style="gap:14px;align-items:start;">
        <!-- PPN MASUKAN -->
        <div class="card" style="padding:14px 16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
            <div>
              <b style="font-size:14px;">🧾 Faktur Pajak Masukan (Kredit PPN)</b>
              <div class="text-muted" style="font-size:11.5px;">Beli bandwidth upstream, colo, OLT/ONT ber-PKP untuk mengurangi PPN Kurang Bayar.</div>
            </div>
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openTaxEntryModal('ppn_masukan')">+ Catat PPN Masukan</button>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>TANGGAL &amp; NO. FAKTUR</th><th>SUPPLIER PKP</th><th class="text-right">DPP BELI</th><th class="text-right">PPN MASUKAN</th><th class="text-right">AKSI</th></tr></thead>
              <tbody>
                ${masukanEntries.length ? masukanEntries.map(e => `
                  <tr>
                    <td><div class="mono" style="font-size:11.5px;font-weight:700;">${esc(e.tx_date)}</div><div class="mono text-muted" style="font-size:11px;">${esc(e.doc_no || '-')}</div></td>
                    <td><b>${esc(e.vendor_name)}</b><div class="mono text-muted" style="font-size:10.5px;">${e.vendor_npwp ? 'NPWP: ' + esc(e.vendor_npwp) : esc(e.notes || '')}</div></td>
                    <td class="text-right mono">${fmtRp(e.dpp_amount)}</td>
                    <td class="text-right mono" style="font-weight:800;color:var(--emerald);">${fmtRp(e.tax_amount)}</td>
                    <td class="text-right"><button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteTaxEntry(${e.id})">✕</button></td>
                  </tr>
                `).join('') : '<tr><td colspan="5" class="text-center text-muted" style="padding:26px;">Belum ada Faktur Pajak Masukan dicatat pada periode ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>

        <!-- RINGKASAN FAKTUR KELUARAN -->
        <div class="card" style="padding:14px 16px;">
          <div style="margin-bottom:10px;">
            <b style="font-size:14px;">📤 Ringkasan PPN Keluaran Periode Ini</b>
            <div class="text-muted" style="font-size:11.5px;">Total DPP &amp; PPN dari tagihan internet pelanggan (${s.cust_count || 0} transaksi) + Voucher Hotspot.</div>
          </div>
          <div style="display:flex;flex-direction:column;gap:8px;font-size:12.5px;">
            <div style="display:flex;justify-content:space-between;padding:8px 10px;background:var(--bg-elevated);border-radius:8px;"><span>PPN Keluaran Tagihan Internet</span><b class="mono">${fmtRp(s.cust_ppn || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;padding:8px 10px;background:var(--bg-elevated);border-radius:8px;"><span>PPN Keluaran Voucher &amp; Reseller</span><b class="mono">${fmtRp(s.voucher_ppn || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;padding:8px 10px;background:var(--bg-elevated);border-radius:8px;"><span>Total PPN Keluaran</span><b class="mono" style="color:var(--rose);">${fmtRp(s.ppn_keluaran || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;padding:8px 10px;background:var(--bg-elevated);border-radius:8px;"><span>Total PPN Masukan</span><b class="mono" style="color:var(--emerald);">-${fmtRp(s.ppn_masukan || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;padding:10px 12px;background:rgba(79,70,229,0.08);border:1px solid rgba(79,70,229,0.28);border-radius:8px;font-weight:800;">
              <span>PPN Kurang / (Lebih) Bayar</span><span class="mono" style="color:var(--accent);">${fmtRp(s.ppn_net_due || 0)}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- DAFTAR INVOICE PELANGGAN -->
      <div class="card" style="padding:14px 16px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
          <b>📄 Rincian Transaksi Pelanggan (${invRows.length} baris)</b>
          <div style="display:flex;gap:6px;align-items:center;">
            <button type="button" class="btn btn-ghost btn-sm" ${_taxInvPage <= 1 ? 'disabled' : ''} onclick="Views.changeTaxInvPage(${_taxInvPage - 1})">‹</button>
            <span class="mono" style="font-size:12px;">Hal ${_taxInvPage} / ${totalInvPages}</span>
            <button type="button" class="btn btn-ghost btn-sm" ${_taxInvPage >= totalInvPages ? 'disabled' : ''} onclick="Views.changeTaxInvPage(${_taxInvPage + 1})">›</button>
          </div>
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>TANGGAL &amp; DOKUMEN</th>
                <th>PELANGGAN</th>
                <th>PAKET &amp; MODE PPN</th>
                <th class="text-right">DPP</th>
                <th class="text-right">PPN KELUARAN</th>
                <th class="text-right">TOTAL (DPP+PPN)</th>
              </tr>
            </thead>
            <tbody>
              ${invSlice.length ? invSlice.map(r => `
                <tr>
                  <td><div class="mono" style="font-size:11.5px;font-weight:700;">${esc(r.date)}</div><div class="mono text-muted" style="font-size:11px;">${esc(r.doc_no)}</div></td>
                  <td><b>${esc(r.customer)}</b><div class="mono text-muted" style="font-size:11px;">${esc(r.customer_code)} • ${esc(r.pop_code)}</div></td>
                  <td><div>${esc(r.package_name)}</div><span class="badge ${r.tax_mode === 'Non-PPN' ? 'badge-muted' : 'badge-info'}" style="font-size:10px;padding:1px 6px;">${esc(r.tax_mode)}</span></td>
                  <td class="text-right mono">${fmtRp(r.dpp)}</td>
                  <td class="text-right mono" style="font-weight:700;color:${Number(r.ppn) > 0 ? 'var(--accent)' : 'var(--text-muted)'};">${fmtRp(r.ppn)}</td>
                  <td class="text-right mono" style="font-weight:800;">${fmtRp(r.total)}</td>
                </tr>
              `).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:26px;">Tidak ada transaksi pelanggan pada periode ini.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;
  } else if (_taxTab === 'bhp_uso') {
    tabContent = `
      <div class="grid-2" style="gap:14px;align-items:start;">
        <!-- PENGURANG BHP/USO -->
        <div class="card" style="padding:14px 16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
            <div>
              <b style="font-size:14px;">✂ Faktor Pengurang Pendapatan Kotor BHP/USO</b>
              <div class="text-muted" style="font-size:11.5px;">Biaya interkoneksi / sewa bandwidth upstream dari penyelenggara berizin (sesuai PP 43/2023).</div>
            </div>
            <button type="button" class="btn btn-gold btn-sm" onclick="Views.openTaxEntryModal('bhp_deduction')">+ Tambah Pengurang BHP</button>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>TANGGAL &amp; BUKTI</th><th>OPERATOR / KETERANGAN</th><th class="text-right">NILAI PENGURANG</th><th class="text-right">AKSI</th></tr></thead>
              <tbody>
                ${dedEntries.length ? dedEntries.map(e => `
                  <tr>
                    <td><div class="mono" style="font-size:11.5px;font-weight:700;">${esc(e.tx_date)}</div><div class="mono text-muted" style="font-size:11px;">${esc(e.doc_no || '-')}</div></td>
                    <td><b>${esc(e.vendor_name)}</b><div class="text-muted" style="font-size:11px;">${esc(e.notes || '')}</div></td>
                    <td class="text-right mono" style="font-weight:800;color:var(--emerald);">${fmtRp(e.dpp_amount)}</td>
                    <td class="text-right"><button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteTaxEntry(${e.id})">✕</button></td>
                  </tr>
                `).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:26px;">Belum ada faktor pengurang BHP/USO pada periode ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>

        <!-- BUKTI SETOR NTPN / SIMFONI PNBP -->
        <div class="card" style="padding:14px 16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
            <div>
              <b style="font-size:14px;">🏛 Riwayat Setoran Pajak &amp; PNBP (NTPN / Simfoni)</b>
              <div class="text-muted" style="font-size:11.5px;">Catat pembayaran PPN DJP, BHP Komdigi, dan Kontribusi USO BAKTI. Bisa langsung potong saldo Buku Kas Global.</div>
            </div>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openTaxEntryModal('payment_ppn')">+ Catat Setoran</button>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>TANGGAL &amp; JENIS</th><th>NTPN / KODE BILLING</th><th>PENERIMA</th><th class="text-right">NOMINAL</th><th class="text-right">AKSI</th></tr></thead>
              <tbody>
                ${payEntries.length ? payEntries.map(e => `
                  <tr>
                    <td><div class="mono" style="font-size:11.5px;font-weight:700;">${esc(e.tx_date)}</div>${entryLabel(e.entry_type)}</td>
                    <td class="mono" style="font-size:11.5px;">${esc(e.doc_no || '-')}${e.cashbook_entry_id ? '<div class="text-muted" style="font-size:10px;">✓ Masuk Buku Kas</div>' : ''}</td>
                    <td><b>${esc(e.vendor_name)}</b><div class="text-muted" style="font-size:11px;">${esc(e.notes || '')}</div></td>
                    <td class="text-right mono" style="font-weight:800;color:var(--accent);">${fmtRp(e.tax_amount)}</td>
                    <td class="text-right"><button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteTaxEntry(${e.id})">✕</button></td>
                  </tr>
                `).join('') : '<tr><td colspan="5" class="text-center text-muted" style="padding:26px;">Belum ada bukti setoran PPN/BHP/USO dicatat.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  } else {
    tabContent = `
      <form id="taxConfigForm" class="card" style="padding:18px;max-width:860px;margin:0 auto;">
        <div style="margin-bottom:14px;">
          <b style="font-size:15px;">⚙ Pengaturan Tarif &amp; Aturan Perhitungan PPN, BHP &amp; USO ISP</b>
          <div class="text-muted" style="font-size:12px;">Sesuaikan aturan fiskal perusahaan Anda (DJP &amp; Kementerian Komdigi / BAKTI).</div>
        </div>
        <div class="form-grid" style="gap:12px;">
          <div class="form-group">
            <label class="form-label">Nama Badan Hukum ISP (PT / CV)</label>
            <input class="input" name="isp_legal_name" value="${esc(cfg.isp_legal_name || '')}">
          </div>
          <div class="form-group">
            <label class="form-label">NPWP Perusahaan</label>
            <input class="input mono" name="isp_npwp" value="${esc(cfg.isp_npwp || '')}" placeholder="00.000.000.0-000.000">
          </div>
          <div class="form-group">
            <label class="form-label">Tarif PPN Standar (%)</label>
            <input type="number" step="0.1" min="0" max="30" class="input mono" name="ppn_rate" value="${cfg.ppn_rate ?? 11}">
          </div>
          <div class="form-group">
            <label class="form-label">Metode DPP PPN</label>
            <select class="input" name="ppn_dpp_mode">
              <option value="standard" ${cfg.ppn_dpp_mode === 'standard' ? 'selected' : ''}>DPP Penuh Standar (100% × Harga)</option>
              <option value="dpp_nilai_lain" ${cfg.ppn_dpp_mode === 'dpp_nilai_lain' ? 'selected' : ''}>DPP Nilai Lain 11/12 (PMK 131/2024 • Tarif 12% = Efektif 11%)</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Tarif BHP Telekomunikasi (%)</label>
            <input type="number" step="0.05" min="0" max="10" class="input mono" name="bhp_rate" value="${cfg.bhp_rate ?? 0.5}">
          </div>
          <div class="form-group">
            <label class="form-label">Tarif Kontribusi USO / KPU (%)</label>
            <input type="number" step="0.05" min="0" max="10" class="input mono" name="uso_rate" value="${cfg.uso_rate ?? 1.25}">
          </div>
          <div class="form-group">
            <label class="form-label">Basis Pengakuan Pendapatan</label>
            <select class="input" name="bhp_basis">
              <option value="cash" ${cfg.bhp_basis === 'cash' ? 'selected' : ''}>Cash Basis (Pendapatan Lunas Tervalidasi)</option>
              <option value="accrual" ${cfg.bhp_basis === 'accrual' ? 'selected' : ''}>Accrual Basis (Saat Invoice Terbit)</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Perlakuan Penjualan Voucher Hotspot</label>
            <select class="input" name="bhp_include_voucher">
              <option value="1" ${cfg.bhp_include_voucher ? 'selected' : ''}>Masukkan Pendapatan Voucher ke PPN &amp; BHP/USO</option>
              <option value="0" ${!cfg.bhp_include_voucher ? 'selected' : ''}>Hanya Tagihan Pelanggan Tetap (Exclude Voucher)</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Pajak pada Harga Jual Voucher</label>
            <select class="input" name="ppn_voucher_included">
              <option value="1" ${cfg.ppn_voucher_included ? 'selected' : ''}>Harga Voucher Sudah Include PPN (Ekstrak DPP &amp; PPN)</option>
              <option value="0" ${!cfg.ppn_voucher_included ? 'selected' : ''}>Voucher Non-PPN / Tidak Ekstrak PPN</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Sertakan Uang PPN ke Dasar BHP/USO?</label>
            <select class="input" name="bhp_include_ppn">
              <option value="0" ${!cfg.bhp_include_ppn ? 'selected' : ''}>Tidak (Hanya dari DPP / Pendapatan Usaha — Standar Akuntansi)</option>
              <option value="1" ${cfg.bhp_include_ppn ? 'selected' : ''}>Ya (Hitung dari Omzet Bruto Termasuk PPN)</option>
            </select>
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;margin-top:14px;">
          <button type="submit" class="btn btn-primary">💾 Simpan Tarif &amp; Aturan Pajak</button>
        </div>
      </form>
    `;
  }

  const activeTaxCnt = [
    _taxFilters.scope !== 'month',
    _taxFilters.pop_filter !== 'all',
    Boolean(_taxFilters.basis),
    Boolean(_taxFilters.q),
    Boolean(_taxFilters.date_from),
    Boolean(_taxFilters.date_to),
  ].filter(Boolean).length;
  const taxFilterOpen = isFinFilterOpen('tax');

  el.innerHTML = `
    <div class="fin-page">
      <!-- HEADER CONTROLS + COLLAPSIBLE FILTER BAR -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="segmented-tabs">
            <button type="button" class="segmented-tab ${_taxTab === 'summary' ? 'active' : ''}" onclick="Views.switchTaxTab('summary')">Ringkasan &amp; Rekap</button>
            <button type="button" class="segmented-tab ${_taxTab === 'ppn_detail' ? 'active' : ''}" onclick="Views.switchTaxTab('ppn_detail')">PPN Keluaran/Masukan</button>
            <button type="button" class="segmented-tab ${_taxTab === 'bhp_uso' ? 'active' : ''}" onclick="Views.switchTaxTab('bhp_uso')">BHP, USO &amp; Setoran</button>
            <button type="button" class="segmented-tab ${_taxTab === 'settings' ? 'active' : ''}" onclick="Views.switchTaxTab('settings')">Tarif &amp; Aturan</button>
          </div>
          <div class="fin-cmd-actions">
            ${renderFinFilterToggle('tax', 'taxFilterPanel', 'taxFilterToggleBtn', 'taxQuickResetBtn', activeTaxCnt, 'Views.resetTaxFilters()')}
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openTaxEntryModal('ppn_masukan')">+ PPN Masukan</button>
            <button type="button" class="btn btn-gold btn-sm" onclick="Views.openTaxEntryModal('bhp_deduction')">- Pengurang BHP</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openTaxEntryModal('payment_ppn')">🏛 Setor</button>
            <a class="btn btn-ghost btn-sm" href="${escJs(buildTaxQueryUrl('api.php?action=tax_report_csv&'))}">⬇ CSV</a>
            <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="window.open('${escJs(buildTaxQueryUrl('print.php?type=tax_report&'))}','_blank','noopener')">🖨 Print / PDF</button>
          </div>
        </div>

        <div id="taxFilterPanel" class="fin-filter-panel ${taxFilterOpen ? '' : 'is-hidden'}">
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <select id="taxScopeSel" class="input" style="max-width:155px;padding:7px 10px;font-size:12px;" onchange="Views.applyTaxFilters()">
              <option value="month" ${_taxFilters.scope === 'month' ? 'selected' : ''}>Bulanan</option>
              <option value="quarter" ${_taxFilters.scope === 'quarter' ? 'selected' : ''}>Triwulanan (Q1–Q4)</option>
              <option value="year" ${_taxFilters.scope === 'year' ? 'selected' : ''}>Tahunan Penuh</option>
              <option value="custom" ${_taxFilters.scope === 'custom' ? 'selected' : ''}>Rentang Tanggal</option>
            </select>
            ${_taxFilters.scope === 'month' ? `
              <input type="month" id="taxPeriodInp" class="input mono" style="max-width:155px;padding:7px 10px;font-size:12px;" value="${esc(_taxFilters.period)}" onchange="Views.applyTaxFilters()">
            ` : ''}
            ${_taxFilters.scope === 'quarter' ? `
              <select id="taxQuarterSel" class="input mono" style="max-width:130px;padding:7px 10px;font-size:12px;" onchange="Views.applyTaxFilters()">
                ${[1, 2, 3, 4].map(q => `<option value="${q}" ${Number(_taxFilters.quarter) === q ? 'selected' : ''}>Triwulan Q${q}</option>`).join('')}
              </select>
              <select id="taxYearSel" class="input mono" style="max-width:110px;padding:7px 10px;font-size:12px;" onchange="Views.applyTaxFilters()">
                ${yearOpts.map(y => `<option value="${y}" ${String(_taxFilters.year) === String(y) ? 'selected' : ''}>${y}</option>`).join('')}
              </select>
            ` : ''}
            ${_taxFilters.scope === 'year' ? `
              <select id="taxYearSel" class="input mono" style="max-width:120px;padding:7px 10px;font-size:12px;" onchange="Views.applyTaxFilters()">
                ${yearOpts.map(y => `<option value="${y}" ${String(_taxFilters.year) === String(y) ? 'selected' : ''}>Tahun ${y}</option>`).join('')}
              </select>
            ` : ''}
            ${_taxFilters.scope === 'custom' ? `
              <input type="date" id="taxFromInp" class="input mono" style="max-width:145px;padding:7px 10px;font-size:12px;" value="${esc(_taxFilters.date_from || win.date_from || '')}" onchange="Views.applyTaxFilters()">
              <input type="date" id="taxToInp" class="input mono" style="max-width:145px;padding:7px 10px;font-size:12px;" value="${esc(_taxFilters.date_to || win.date_to || '')}" onchange="Views.applyTaxFilters()">
            ` : ''}
            <select id="taxBasisSel" class="input" style="max-width:190px;padding:7px 10px;font-size:12px;" onchange="Views.applyTaxFilters()">
              <option value="cash" ${basis === 'cash' ? 'selected' : ''}>Basis: Cash (Dana Lunas)</option>
              <option value="accrual" ${basis === 'accrual' ? 'selected' : ''}>Basis: Accrual (Invoice Terbit)</option>
            </select>
            ${pops.length > 1 ? `
              <select id="taxPopSel" class="input" style="max-width:160px;padding:7px 10px;font-size:12px;" onchange="Views.applyTaxFilters()">
                <option value="all" ${_taxFilters.pop_filter === 'all' ? 'selected' : ''}>Semua Cabang POP</option>
                ${pops.map(p => `<option value="${p.id}" ${String(_taxFilters.pop_filter) === String(p.id) ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}
              </select>
            ` : ''}
            <input id="taxSearchInp" class="input" style="max-width:210px;padding:7px 10px;font-size:12px;" value="${esc(_taxFilters.q)}" placeholder="🔍 Cari faktur / pelanggan / NTPN..." onkeydown="if(event.key==='Enter')Views.applyTaxFilters()">
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyTaxFilters()">Terapkan</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetTaxFilters()">↺ Reset</button>
          </div>
        </div>
      </div>

      <!-- Compact 4 Executive KPIs -->
      ${renderFinKpis([
        {
          key: 'ppn', tone: 'fin-tone-slate',
          title: Number(s.ppn_net_due || 0) >= 0 ? 'PPN Kurang Bayar' : 'PPN Lebih Bayar',
          value: fmtRp(Math.abs(Number(s.ppn_net_due || 0))),
          pill: `PPN ${cfg.effective_ppn_rate || 11}%`,
          meta: `Keluaran ${fmtRp(s.ppn_keluaran || 0)} − Masukan ${fmtRp(s.ppn_masukan || 0)}`,
        },
        {
          key: 'bhp', tone: 'fin-tone-sky',
          title: `BHP Telekomunikasi (${cfg.bhp_rate ?? 0.5}%)`,
          value: fmtRp(s.bhp_due || 0),
          pill: Number(s.bhp_unpaid || 0) <= 0 ? 'Lunas' : 'Komdigi',
          meta: `Dasar: ${fmtRp(s.bhp_uso_base || 0)} • Setor: ${fmtRp(s.bhp_paid || 0)}`,
        },
        {
          key: 'uso', tone: 'fin-tone-emerald',
          title: `Kontribusi USO / KPU (${cfg.uso_rate ?? 1.25}%)`,
          value: fmtRp(s.uso_due || 0),
          pill: 'BAKTI 1,25%',
          meta: `Sisa blm setor: ${fmtRp(s.uso_unpaid || 0)}`,
        },
        {
          key: 'rem', tone: Number(s.total_remaining_all || 0) > 0 ? 'fin-tone-rose' : 'fin-tone-teal',
          title: 'Total Sisa Wajib Setor',
          value: fmtRp(s.total_remaining_all || 0),
          pill: `Setor ${fmtRp(s.total_paid_all || 0)}`,
          valStyle: Number(s.total_remaining_all || 0) > 0 ? 'color:var(--rose);' : 'color:var(--emerald);',
          meta: `Total Kewajiban: ${fmtRp(s.total_all_obligations || 0)}`,
        },
      ], null, 4)}

      ${tabContent}
    </div>
  `;

  document.getElementById('taxConfigForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const fd = Object.fromEntries(new FormData(e.target).entries());
      const resSave = await api('tax_config_save', { method: 'POST', body: fd });
      toast(resSave.message || 'Aturan pajak tersimpan.', 'success');
      tax_report(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function switchTaxTab(tab) {
  _taxTab = tab;
  const el = document.getElementById('viewContainer');
  if (el) tax_report(el);
}

function applyTaxFilters() {
  _taxFilters.scope = document.getElementById('taxScopeSel')?.value || 'month';
  if (document.getElementById('taxPeriodInp')) _taxFilters.period = document.getElementById('taxPeriodInp').value;
  if (document.getElementById('taxYearSel')) _taxFilters.year = document.getElementById('taxYearSel').value;
  if (document.getElementById('taxQuarterSel')) _taxFilters.quarter = document.getElementById('taxQuarterSel').value;
  if (document.getElementById('taxFromInp')) _taxFilters.date_from = document.getElementById('taxFromInp').value;
  if (document.getElementById('taxToInp')) _taxFilters.date_to = document.getElementById('taxToInp').value;
  _taxFilters.basis = document.getElementById('taxBasisSel')?.value || '';
  if (document.getElementById('taxPopSel')) _taxFilters.pop_filter = document.getElementById('taxPopSel').value;
  _taxFilters.q = document.getElementById('taxSearchInp')?.value || '';
  _taxInvPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) tax_report(el);
}

function resetTaxFilters() {
  _taxFilters = {
    scope: 'month',
    period: new Date().toISOString().slice(0, 7),
    year: String(new Date().getFullYear()),
    quarter: String(Math.ceil((new Date().getMonth() + 1) / 3)),
    date_from: '',
    date_to: '',
    basis: '',
    pop_filter: 'all',
    q: '',
  };
  _taxInvPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) tax_report(el);
}

function jumpTaxMonth(ym) {
  _taxFilters.scope = 'month';
  _taxFilters.period = ym;
  _taxFilters.year = ym.slice(0, 4);
  _taxInvPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) tax_report(el);
}

function changeTaxInvPage(p) {
  _taxInvPage = Math.max(1, Number(p || 1));
  const el = document.getElementById('viewContainer');
  if (el) tax_report(el);
}

function openTaxEntryModal(defaultType = 'ppn_masukan') {
  const accounts = _taxCache?.cash_accounts || [];
  const summary = _taxCache?.summary || {};
  const today = new Date().toISOString().slice(0, 10);
  const isPay = String(defaultType).startsWith('payment_');

  openModal('Catat Faktur Pajak / Pengurang BHP / Bukti Setor', `
    <form id="taxEntryForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Jenis Pencatatan *</label>
          <select class="input" name="entry_type" id="txTypeSel">
            <option value="ppn_masukan" ${defaultType === 'ppn_masukan' ? 'selected' : ''}>🧾 PPN Masukan (Faktur Pembelian Bandwidth / OLT / ONT PKP)</option>
            <option value="bhp_deduction" ${defaultType === 'bhp_deduction' ? 'selected' : ''}>✂ Faktor Pengurang BHP/USO (Interkoneksi / NAP Upstream)</option>
            <option value="payment_ppn" ${defaultType === 'payment_ppn' ? 'selected' : ''}>🏛 Bukti Setor PPN ke Kas Negara (NTPN DJP)</option>
            <option value="payment_bhp" ${defaultType === 'payment_bhp' ? 'selected' : ''}>🏛 Bukti Setor BHP Telekomunikasi 0,5% (Simfoni PNBP)</option>
            <option value="payment_uso" ${defaultType === 'payment_uso' ? 'selected' : ''}>🏛 Bukti Setor Kontribusi USO / KPU 1,25% (BAKTI)</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Tanggal Transaksi *</label><input type="date" class="input mono" name="tx_date" required value="${today}"></div>
        <div class="form-group"><label class="form-label">No. Faktur Pajak / NTPN / Kode Billing</label><input class="input mono" name="doc_no" placeholder="010.004-26.xxx atau NTPN"></div>
        <div class="form-group"><label class="form-label" id="txVendorLbl">Nama Vendor PKP / Instansi Penerima *</label><input class="input" name="vendor_name" id="txVendorInp" required placeholder="PT Telkom / NAP / DJP / Komdigi"></div>
        <div class="form-group" id="txNpwpWrap"><label class="form-label">NPWP Vendor (Opsional)</label><input class="input mono" name="vendor_npwp" placeholder="01.xxx.xxx.x-xxx.000"></div>
        <div class="form-group" id="txDppWrap"><label class="form-label" id="txDppLbl">Nilai DPP Pembelian / Pengurang (Rp)</label><input type="number" min="0" step="1000" class="input mono" name="dpp_amount" id="txDppInp" value="0"></div>
        <div class="form-group" id="txTaxWrap"><label class="form-label" id="txTaxLbl">Nominal PPN / Setoran (Rp) *</label><input type="number" min="0" step="100" class="input mono" name="tax_amount" id="txTaxInp" value="${defaultType === 'payment_ppn' ? Math.round(summary.ppn_unpaid || 0) : 0}"></div>
        <div class="form-group full" id="txCashbookWrap" style="${isPay ? '' : 'display:none;'}">
          <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
            <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;cursor:pointer;margin-bottom:8px;">
              <input type="checkbox" name="record_cashbook" value="1" checked style="width:auto;">
              Sekalian potong saldo dari Buku Kas Global (Kas Keluar)
            </label>
            <select class="input" name="account_id">
              ${accounts.map(a => `<option value="${a.id}">${esc(a.name)} (${esc(a.code)})</option>`).join('')}
            </select>
          </div>
        </div>
        <div class="form-group full"><label class="form-label">Catatan / Keterangan</label><input class="input" name="notes" placeholder="Keterangan invoice vendor atau masa pajak"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Catatan Pajak</button>
      </div>
    </form>
  `, 620);

  const typeSel = document.getElementById('txTypeSel');
  const dppInp = document.getElementById('txDppInp');
  const taxInp = document.getElementById('txTaxInp');
  const vendorInp = document.getElementById('txVendorInp');
  const syncMode = () => {
    const t = typeSel?.value || 'ppn_masukan';
    const isPayNow = t.startsWith('payment_');
    const isDedNow = t === 'bhp_deduction';
    const cbWrap = document.getElementById('txCashbookWrap');
    const dppWrap = document.getElementById('txDppWrap');
    const taxWrap = document.getElementById('txTaxWrap');
    const npwpWrap = document.getElementById('txNpwpWrap');
    if (cbWrap) cbWrap.style.display = isPayNow ? '' : 'none';
    if (dppWrap) dppWrap.style.display = isPayNow ? 'none' : '';
    if (taxWrap) taxWrap.style.display = isDedNow ? 'none' : '';
    if (npwpWrap) npwpWrap.style.display = isPayNow ? 'none' : '';

    const autoVendors = ['Kas Negara (e-Billing DJP)', 'PNBP Komdigi (Simfoni)', 'BAKTI Komdigi (Kontribusi USO)'];
    const curV = vendorInp?.value || '';
    const isAutoV = curV === '' || autoVendors.includes(curV);
    if (t === 'payment_ppn' && vendorInp && isAutoV) vendorInp.value = autoVendors[0];
    if (t === 'payment_bhp' && vendorInp && isAutoV) vendorInp.value = autoVendors[1];
    if (t === 'payment_uso' && vendorInp && isAutoV) vendorInp.value = autoVendors[2];
    if (!isPayNow && vendorInp && autoVendors.includes(curV)) vendorInp.value = '';
    if (t === 'payment_ppn' && taxInp) taxInp.value = Math.round(summary.ppn_unpaid || 0);
    if (t === 'payment_bhp' && taxInp) taxInp.value = Math.round(summary.bhp_unpaid || 0);
    if (t === 'payment_uso' && taxInp) taxInp.value = Math.round(summary.uso_unpaid || 0);
  };
  typeSel?.addEventListener('change', syncMode);
  dppInp?.addEventListener('input', () => {
    if (typeSel?.value === 'ppn_masukan' && taxInp) {
      const rate = Number(_taxCache?.config?.effective_ppn_rate || 11);
      taxInp.value = Math.round(Number(dppInp.value || 0) * (rate / 100));
    }
  });
  syncMode();

  document.getElementById('taxEntryForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const fd = Object.fromEntries(new FormData(e.target).entries());
      const res = await api('tax_entry_add', { method: 'POST', body: fd });
      closeModal();
      toast(res.message || 'Catatan pajak tersimpan.', 'success');
      const el = document.getElementById('viewContainer');
      if (el) tax_report(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteTaxEntry(id) {
  if (!confirm('Hapus catatan pajak ini? Jika terhubung ke Buku Kas Global, mutasi terkait ikut dibatalkan.')) return;
  try {
    await api('tax_entry_delete', { method: 'POST', body: { id } });
    toast('Catatan pajak dihapus.', 'warning');
    const el = document.getElementById('viewContainer');
    if (el) tax_report(el);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  tax_report,
  switchTaxTab,
  applyTaxFilters,
  resetTaxFilters,
  jumpTaxMonth,
  changeTaxInvPage,
  openTaxEntryModal,
  deleteTaxEntry,
};
