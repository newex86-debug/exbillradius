import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state, updateBookingBadge, EXEC_ICONS, getInitials } from './shared.js?v=11.83';

let _dashTxTab = 'all';

// =========================================================================
// 1. EXECUTIVE COMMAND CENTER (DASHBOARD)
// =========================================================================
async function dashboard(el) {
  const res = await api('dashboard');
  const d = res.data;
  const k = d.kpis;

  // Update sidebar pills
  const bCust = document.getElementById('badgeCustTotal');
  if (bCust) bCust.textContent = k.customers_total;
  const bFree = document.getElementById('badgeFreeCust');
  if (bFree) { bFree.textContent = k.customers_free || 0; bFree.style.display = Number(k.customers_free || 0) > 0 ? 'inline-flex' : 'none'; }
  const bOver = document.getElementById('badgeOverdue');
  if (bOver) { bOver.textContent = k.overdue_count; bOver.style.display = k.overdue_count > 0 ? 'inline-flex' : 'none'; }
  const bTkt = document.getElementById('badgeTickets');
  if (bTkt) { bTkt.textContent = k.open_tickets; bTkt.style.display = k.open_tickets > 0 ? 'inline-flex' : 'none'; }
  updateBookingBadge(k.booking_stats || { open_pipeline: k.open_bookings });

  const allPayments = d.recent_payments || [];
  const filteredPayments = allPayments.filter(p => {
    const m = String(p.method || '').toLowerCase();
    if (_dashTxTab === 'qris') return m.includes('qris') || m.includes('va') || m.includes('bank') || m.includes('transfer');
    if (_dashTxTab === 'cash') return m.includes('tunai') || m.includes('kas') || m.includes('loket');
    return true;
  });

  const pkgDist = d.package_distribution || [];
  const healthPct = Math.round(Math.max(0, Math.min(100, Number(k.health_index || 0))));
  const collectPct = Math.round(Math.max(0, Math.min(100, Number(k.collection_rate || 0))));

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:16px;">
      <!-- ROW 1: 4 EXECUTIVE EXRADIUS KPI CARDS -->
      <div class="crm-tiles-grid" style="margin-bottom:0;">
        <button type="button" class="crm-tile dash-kpi-tile" style="--tile-accent:#1e293b;--tile-soft:rgba(30,41,59,0.06);" onclick="App.navigate('finance')">
          <div class="crm-tile-top">
            <div class="crm-tile-left">
              <div class="crm-tile-icon">${EXEC_ICONS.wallet}</div>
              <span class="crm-tile-title">Omzet Terkumpul</span>
            </div>
            <span class="crm-tile-pill mono">${esc(d.period)}</span>
          </div>
          <div class="crm-tile-val-row">
            <div class="crm-tile-num">${fmtRp(k.collected_month)}</div>
          </div>
          <div class="crm-tile-track" style="height:4px;">
            <div class="crm-tile-fill" style="width:${collectPct}%;background:#1e293b;"></div>
          </div>
          <div class="crm-tile-meta">MRR <b class="mono" style="color:var(--text-primary);">${fmtRp(k.mrr)}</b> &bull; <b style="color:var(--emerald);">${collectPct}% tertagih</b></div>
        </button>

        <button type="button" class="crm-tile crm-tile-emerald dash-kpi-tile" onclick="App.navigate('customer_monitor')">
          <div class="crm-tile-top">
            <div class="crm-tile-left">
              <div class="crm-tile-icon">${EXEC_ICONS.users}</div>
              <span class="crm-tile-title">Pelanggan Aktif</span>
            </div>
            <span class="crm-tile-pill mono">${k.sessions_online} Online</span>
          </div>
          <div class="crm-tile-val-row">
            <div class="crm-tile-num">${k.customers_active}<span class="crm-tile-unit">/ ${k.customers_total}</span></div>
          </div>
          <div class="crm-tile-track" style="height:4px;">
            <div class="crm-tile-fill" style="width:${Math.round(Math.min(100, (Number(k.customers_active || 0) / Math.max(1, Number(k.customers_total || 1))) * 100))}%;"></div>
          </div>
          <div class="crm-tile-meta"><span style="color:var(--emerald);font-weight:700;">● ${k.sessions_online} Sesi RADIUS</span> &bull; <span style="color:${Number(k.customers_isolated) > 0 ? 'var(--rose)' : 'var(--text-muted)'};font-weight:700;">${k.customers_isolated} Isolir</span></div>
        </button>

        <button type="button" class="crm-tile crm-tile-rose dash-kpi-tile" onclick="App.navigate('invoices')">
          <div class="crm-tile-top">
            <div class="crm-tile-left">
              <div class="crm-tile-icon">${EXEC_ICONS.clock}</div>
              <span class="crm-tile-title">Tagihan Belum Lunas</span>
            </div>
            <span class="crm-tile-pill mono">${k.overdue_count} Jatuh Tempo</span>
          </div>
          <div class="crm-tile-val-row">
            <div class="crm-tile-num" style="color:${Number(k.outstanding_month) > 0 ? 'var(--rose)' : 'var(--text-primary)'};">${fmtRp(k.outstanding_month)}</div>
          </div>
          <div class="crm-tile-track" style="height:4px;">
            <div class="crm-tile-fill" style="width:${Math.max(0, 100 - collectPct)}%;"></div>
          </div>
          <div class="crm-tile-meta">Bln lalu: <b>${k.overdue_prev_count || 0}</b> (${fmtRp(k.overdue_prev_amount || 0)}) &bull; JT bln ini: <b>${k.overdue_current_count || 0}</b></div>
        </button>

        <button type="button" class="crm-tile dash-kpi-tile" style="--tile-accent:#0f172a;--tile-soft:rgba(15,23,42,0.08);" onclick="App.navigate('intelligence')">
          <div class="crm-tile-top">
            <div class="crm-tile-left">
              <div class="crm-tile-icon">${EXEC_ICONS.trendUp}</div>
              <span class="crm-tile-title">Kesehatan &amp; Profit</span>
            </div>
            <span class="crm-tile-pill mono" style="background:var(--emerald-soft);color:var(--emerald);">Skor ${healthPct}%</span>
          </div>
          <div class="crm-tile-val-row">
            <div class="crm-tile-num" style="color:var(--emerald);">${fmtRp(k.net_profit_month)}</div>
          </div>
          <div class="crm-tile-track" style="height:4px;">
            <div class="crm-tile-fill" style="width:${healthPct}%;background:linear-gradient(90deg,#1e293b,#16654e);"></div>
          </div>
          <div class="crm-tile-meta">Laba bersih bulan ini &bull; <b>${k.open_tickets}</b> tiket SLA</div>
        </button>
      </div>

      <!-- ROW 2: REVENUE ANALYTICS + PACKAGE DISTRIBUTION -->
      <div class="grid-12" style="margin-bottom:0;">
        <div class="card dash-card-accent">
          <div class="card-header" style="margin-bottom:10px;flex-wrap:wrap;">
            <div>
              <h3 class="card-title">Pendapatan &amp; Proyeksi 3 Bulan</h3>
              <div class="card-subtitle">Realisasi omzet lunas, beban operasional &bull; Proyeksi bulan depan <span class="badge mono" style="background:var(--accent-soft);color:var(--accent-hover);font-size:11px;padding:2px 8px;">${fmtRp(d.ai_highlights?.summary?.projected_next_month_revenue || 0)}</span></div>
            </div>
            <div class="exec-legend">
              <span class="exec-legend-item"><i class="exec-dot" style="background:#1e293b;"></i>Omzet Lunas</span>
              <span class="exec-legend-item"><i class="exec-dot" style="background:#9f2942;"></i>Beban Ops</span>
              <span class="exec-legend-item"><i class="exec-dot" style="background:#8a5a14;"></i>Proyeksi</span>
            </div>
          </div>
          <canvas id="dashRevenueCanvas"></canvas>
        </div>

        <div class="card" style="display:flex;flex-direction:column;justify-content:space-between;">
          <div class="card-header" style="margin-bottom:6px;">
            <div>
              <h3 class="card-title">Distribusi Paket</h3>
              <div class="card-subtitle">Sebaran pelanggan per paket layanan</div>
            </div>
            <span class="badge badge-info mono">${pkgDist.length} Paket</span>
          </div>
          <div style="flex:1;display:flex;align-items:center;">
            <canvas id="dashDonutCanvas"></canvas>
          </div>
          <div style="display:flex;justify-content:space-between;align-items:center;padding-top:10px;border-top:1px solid var(--border);font-size:12px;">
            <span class="text-muted">Total <b style="color:var(--text-primary);">${k.customers_total}</b> pelanggan terdaftar</span>
            <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('packages')">Kelola Paket →</button>
          </div>
        </div>
      </div>

      <!-- ROW 3: RECENT TRANSACTIONS + OPERATIONS & LIVE TRAFFIC -->
      <div class="grid-12" style="margin-bottom:0;align-items:start;">
        <div class="card">
          <div class="card-header" style="margin-bottom:12px;flex-wrap:wrap;">
            <div>
              <h3 class="card-title">Pembayaran Terbaru</h3>
              <div class="card-subtitle">Transaksi setoran &amp; pelunasan invoice terakhir</div>
            </div>
            <div class="segmented-tabs">
              <button type="button" class="segmented-tab ${_dashTxTab === 'all' ? 'active' : ''}" onclick="Views.setDashboardTxTab('all')">Semua</button>
              <button type="button" class="segmented-tab ${_dashTxTab === 'qris' ? 'active' : ''}" onclick="Views.setDashboardTxTab('qris')">Transfer / QRIS</button>
              <button type="button" class="segmented-tab ${_dashTxTab === 'cash' ? 'active' : ''}" onclick="Views.setDashboardTxTab('cash')">Tunai</button>
            </div>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Pelanggan</th>
                  <th>Metode</th>
                  <th class="text-right">Nominal</th>
                  <th class="text-right">Struk</th>
                </tr>
              </thead>
              <tbody>
                ${filteredPayments.length ? filteredPayments.slice(0, 7).map((p) => `
                  <tr>
                    <td>
                      <div style="display:flex;align-items:center;gap:9px;">
                        <span class="psb-avatar" style="width:30px;height:30px;font-size:11px;">${esc(getInitials(p.full_name))}</span>
                        <div style="min-width:0;">
                          <div style="font-weight:700;cursor:pointer;color:var(--text-primary);font-size:12.5px;" onclick="Views.openCustomerDrawer(${p.customer_id || 0})">${esc(p.full_name)}</div>
                          <div class="text-muted mono" style="font-size:10.5px;">${esc(p.invoice_no)}</div>
                        </div>
                      </div>
                    </td>
                    <td><span class="badge badge-muted" style="font-size:10.5px;">${esc(p.method)}</span></td>
                    <td class="text-right mono" style="font-weight:700;color:var(--emerald);">${fmtRp(p.amount)}</td>
                    <td class="text-right"><a class="btn btn-ghost btn-sm" href="print.php?type=thermal&invoice_id=${p.invoice_id}" target="_blank" title="Cetak Struk">🖨</a></td>
                  </tr>
                `).join('') : `<tr><td colspan="4" class="text-center text-muted" style="padding:28px;">Belum ada transaksi pada filter ini.</td></tr>`}
              </tbody>
            </table>
          </div>
        </div>

        <div style="display:flex;flex-direction:column;gap:16px;">
          <div class="card dash-card-accent">
            <div class="card-header" style="margin-bottom:10px;">
              <div>
                <h3 class="card-title">Kontrol Cepat Operasional</h3>
                <div class="card-subtitle">Antrean kerja &amp; tindakan harian</div>
              </div>
            </div>
            <div class="exec-action-list" style="margin-bottom:12px;">
              <button type="button" class="exec-action-row" onclick="App.navigate('bookings_ready')">
                <span style="display:inline-flex;align-items:center;gap:8px;"><span>⚡</span><span>Antrean Siap Aktivasi PSB</span></span>
                <span class="badge badge-info mono">${k.open_bookings || 0}</span>
              </button>
              <button type="button" class="exec-action-row" onclick="App.navigate('customer_settlements')">
                <span style="display:inline-flex;align-items:center;gap:8px;"><span>✓</span><span>Validasi Setoran Pelanggan</span></span>
                <span class="badge badge-success mono">Antrean</span>
              </button>
              <button type="button" class="exec-action-row" onclick="Views.openInvoicesFiltered({ tab: 'overdue_prev' })">
                <span style="display:inline-flex;align-items:center;gap:8px;"><span>📅</span><span>Menunggak dari Bulan Lalu</span></span>
                <span class="badge ${Number(k.overdue_prev_count) > 0 ? 'badge-danger' : 'badge-muted'} mono">${k.overdue_prev_count || 0} Inv • ${fmtRp(k.overdue_prev_amount || 0)}</span>
              </button>
              <button type="button" class="exec-action-row" onclick="Views.openInvoicesFiltered({ tab: 'overdue_current' })">
                <span style="display:inline-flex;align-items:center;gap:8px;"><span>⏳</span><span>Lewat Jatuh Tempo Bulan Ini</span></span>
                <span class="badge ${Number(k.overdue_current_count) > 0 ? 'badge-warning' : 'badge-muted'} mono">${k.overdue_current_count || 0} Inv • ${fmtRp(k.overdue_current_amount || 0)}</span>
              </button>
              <button type="button" class="exec-action-row" onclick="App.navigate('tickets')">
                <span style="display:inline-flex;align-items:center;gap:8px;"><span>🛠</span><span>Tiket Gangguan SLA</span></span>
                <span class="badge ${Number(k.open_tickets) > 0 ? 'badge-warning' : 'badge-muted'} mono">${k.open_tickets}</span>
              </button>
            </div>
            <div style="display:flex;gap:8px;">
              <button type="button" class="btn btn-primary btn-sm" style="flex:1;" onclick="Views.openGenerateInvoicesModal()">+ Terbitkan Tagihan</button>
              <button type="button" class="btn btn-danger btn-sm" onclick="Views.runAutoIsolir()">Auto Isolir</button>
            </div>
          </div>

          <div class="card">
            <div class="card-header" style="margin-bottom:6px;">
              <div>
                <h3 class="card-title">Traffic Core Jaringan</h3>
                <div class="card-subtitle">Throughput agregat router real-time</div>
              </div>
              <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('noc')">NOC →</button>
            </div>
            <canvas id="liveTrafficCanvas"></canvas>
          </div>
        </div>
      </div>
    </div>
  `;

  requestAnimationFrame(() => {
    NexaCharts.renderRevenueChart(document.getElementById('dashRevenueCanvas'), d.revenue_chart, d.forecast_chart, 240);
    NexaCharts.renderDonutChart(document.getElementById('dashDonutCanvas'), pkgDist, 215);
    NexaCharts.renderLiveTrafficChart(document.getElementById('liveTrafficCanvas'), state.rxSeries, state.txSeries, 155);
  });
}

function setDashboardTxTab(tab) {
  _dashTxTab = tab;
  const el = document.getElementById('viewContainer');
  if (el) dashboard(el);
}

// =========================================================================
// 2. SMART AI INTELLIGENCE HUB
// =========================================================================
async function intelligence(el) {
  const res = await api('intelligence');
  const d = res.data;
  const s = d.summary;

  el.innerHTML = `
    <div class="grid-kpi">
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">ISP Health Index</span><div class="kpi-icon">AI</div></div>
        <div class="kpi-value" style="color:var(--emerald);">${s.health_index} / 100</div>
        <div class="kpi-meta">Indeks gabungan retensi, billing &amp; optik</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">MRR Berisiko Churn</span><div class="kpi-icon" style="background:var(--rose-soft);color:var(--rose);">!</div></div>
        <div class="kpi-value" style="color:var(--rose);">${fmtRp(s.at_risk_mrr)}</div>
        <div class="kpi-meta">${s.high_risk_customers} pelanggan butuh tindakan proaktif</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">Proyeksi Bulan Depan</span><div class="kpi-icon" style="background:var(--gold-soft);color:var(--gold);">↗</div></div>
        <div class="kpi-value" style="color:var(--gold);">${fmtRp(s.projected_next_month_revenue)}</div>
        <div class="kpi-meta">Pertumbuhan organik +${d.forecast.monthly_growth_pct}% / bulan</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">Anomali Jaringan</span><div class="kpi-icon" style="background:var(--amber-soft);color:var(--amber);">⚡</div></div>
        <div class="kpi-value">${s.network_anomalies}</div>
        <div class="kpi-meta">Deteksi redaman &lt;-25 dBm &amp; ODP penuh</div>
      </div>
    </div>

    <div class="grid-3">
      ${d.forecast.projections.map(p => `
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
            <span class="badge badge-info">Proyeksi ${esc(p.label)}</span>
            <span class="badge badge-success">Akurasi ${p.confidence}%</span>
          </div>
          <div style="font-size:24px;font-weight:800;color:var(--gold);margin-bottom:8px;">${fmtRp(p.predicted_revenue)}</div>
          <div class="text-secondary" style="font-size:12px;">
            Optimis: <b style="color:var(--emerald);">${fmtRp(p.optimistic)}</b> &nbsp;|&nbsp;
            Konservatif: <b>${fmtRp(p.conservative)}</b>
          </div>
        </div>
      `).join('')}
    </div>

    <div class="card" style="margin-bottom:20px;">
      <div class="card-header">
        <div>
          <h3 class="card-title">AI Churn Risk Radar (Prediksi Potensi Berhenti Berlangganan)</h3>
          <div class="card-subtitle">Dihitung otomatis dari pola keterlambatan, status isolir, redaman optik (-dBm), dan tiket gangguan</div>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Pelanggan</th><th>Paket / MRR</th><th>Skor Risiko</th><th>Faktor Pemicu</th><th>Rekomendasi AI</th><th>Aksi</th></tr></thead>
          <tbody>
            ${d.churn_radar.map(c => {
              const barColor = c.risk_score >= 70 ? 'var(--rose)' : (c.risk_score >= 45 ? 'var(--amber)' : 'var(--emerald)');
              return `
                <tr>
                  <td>
                    <div style="font-weight:700;cursor:pointer;color:var(--accent);" onclick="Views.openCustomerDrawer(${c.customer_id})">${esc(c.full_name)}</div>
                    <div class="text-muted mono" style="font-size:11px;">${esc(c.customer_code)} • ${esc(c.area)} • ${opticalBadge(c.rx_power_dbm)}</div>
                  </td>
                  <td>
                    <div>${esc(c.package_name)}</div>
                    <div class="mono text-secondary">${fmtRp(c.mrr)}/bln</div>
                  </td>
                  <td style="min-width:130px;">
                    <div style="display:flex;justify-content:space-between;font-size:12px;font-weight:700;margin-bottom:4px;">
                      <span style="color:${barColor};">${c.risk_score}%</span>
                      <span>${c.risk_level.toUpperCase()}</span>
                    </div>
                    <div class="progress-track"><div class="progress-fill" style="width:${c.risk_score}%;background:${barColor};"></div></div>
                  </td>
                  <td style="max-width:210px;font-size:12px;">${c.factors.map(f => `<div>• ${esc(f)}</div>`).join('')}</td>
                  <td style="max-width:230px;font-size:12px;color:var(--text-secondary);">${esc(c.recommendation)}</td>
                  <td>
                    <button class="btn btn-primary btn-sm" onclick="Views.quickSendWa(${c.customer_id}, '${escJs(c.full_name)}', '${escJs(c.phone)}', 'Halo ${escJs(c.full_name)}, tim VIP ${escJs(state?.branding?.isp_name || state?.ispName || 'ISP')} memantau layanan Anda dan siap membantu memastikan koneksi selalu optimal.')">💬 WA Follow-up</button>
                  </td>
                </tr>`;
            }).join('')}
          </tbody>
        </table>
      </div>
    </div>

    <div class="grid-2">
      <div class="card">
        <div class="card-header">
          <div>
            <h3 class="card-title">Radar Anomali Optik &amp; Kapasitas ODP</h3>
            <div class="card-subtitle">Peringatan dini sebelum terjadi komplain pelanggan</div>
          </div>
        </div>
        ${d.anomalies.length ? d.anomalies.map(a => `
          <div style="padding:12px 14px;border-radius:12px;border:1px solid var(--border);margin-bottom:10px;background:var(--bg-elevated);">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
              <b style="font-size:13px;">${esc(a.title)}</b>
              ${statusBadge(a.severity)}
            </div>
            <div class="text-secondary" style="font-size:12px;">${esc(a.detail)}</div>
          </div>
        `).join('') : '<div class="text-secondary">Tidak ada anomali jaringan terdeteksi. Semua ODP &amp; redaman optik dalam kondisi prima!</div>'}
      </div>

      <div class="card">
        <div class="card-header">
          <div>
            <h3 class="card-title">Smart Collection Assistant (Prioritas Penagihan)</h3>
            <div class="card-subtitle">Diurutkan otomatis berdasarkan nilai tagihan &amp; lama keterlambatan</div>
          </div>
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Pelanggan</th><th>Tagihan</th><th>Aksi Disarankan</th><th>Proses</th></tr></thead>
            <tbody>
              ${d.smart_collections.slice(0, 7).map(sc => `
                <tr>
                  <td>
                    <div style="font-weight:600;">${esc(sc.full_name)}</div>
                    <div class="text-muted mono" style="font-size:11px;">${esc(sc.invoice_no)} ${sc.days_overdue > 0 ? `• Telat ${sc.days_overdue}h` : ''}</div>
                  </td>
                  <td class="mono" style="font-weight:700;">${fmtRp(sc.total_amount)}</td>
                  <td style="font-size:12px;">${esc(sc.suggested_action)}</td>
                  <td><button class="btn ${Number(sc.customer_pending_collector_cnt || 0) > 0 || Number(sc.pending_amount || 0) > 0 ? 'btn-ghost' : 'btn-emerald'} btn-sm" onclick="Views.openPayModal(${sc.invoice_id}, '${escJs(sc.invoice_no)}', '${escJs(sc.full_name)}', ${sc.total_amount}, ${sc.paid_amount || 0}, ${sc.pending_amount || 0}, {custPendCnt:${Number(sc.customer_pending_collector_cnt || 0)},custPendAmt:${Number(sc.customer_pending_collector_amount || 0)}})">${Number(sc.customer_pending_collector_cnt || 0) > 0 || Number(sc.pending_amount || 0) > 0 ? '⏳ Antrean' : 'Bayar'}</button></td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}


export const exportsMap = {
  dashboard,
  setDashboardTxTab,
  intelligence,
};
