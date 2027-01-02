import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, canViewMoney, state, updateBookingBadge, EXEC_ICONS, getInitials } from './shared.js?v=12.69';

let _dashTxTab = 'all';

// =========================================================================
// 1. EXECUTIVE COMMAND CENTER (DASHBOARD)
// =========================================================================
async function dashboard(el) {
  const res = await api('dashboard');
  const d = res.data;
  const k = d.kpis;
  const showMoney = canViewMoney() && d.can_view_money !== false;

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
  const revHist = d.revenue_chart || [];
  const projRevNext = Number(d.ai_highlights?.summary?.projected_next_month_revenue || d.forecast_chart?.[0]?.predicted_revenue || 0);
  const realizedHist = revHist.filter(h => Number(h.revenue || 0) > 0);
  const avgOmzet = realizedHist.length ? realizedHist.reduce((s, h) => s + Number(h.revenue || 0), 0) / realizedHist.length : 0;
  const avgBeban = realizedHist.length ? realizedHist.reduce((s, h) => s + Number(h.expense || 0), 0) / realizedHist.length : 0;

  if (!showMoney) {
    el.innerHTML = `
      <div style="display:flex;flex-direction:column;gap:16px;">
        <div class="crm-tiles-grid" style="margin-bottom:0;">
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

          <button type="button" class="crm-tile crm-tile-rose dash-kpi-tile" onclick="App.navigate('customers')">
            <div class="crm-tile-top">
              <div class="crm-tile-left">
                <div class="crm-tile-icon">${EXEC_ICONS.clock}</div>
                <span class="crm-tile-title">Status Tunggakan</span>
              </div>
              <span class="crm-tile-pill mono">${esc(d.period)}</span>
            </div>
            <div class="crm-tile-val-row">
              <div class="crm-tile-num" style="color:${Number(k.overdue_count) > 0 ? 'var(--rose)' : 'var(--text-primary)'};">${k.overdue_count}<span class="crm-tile-unit">Jatuh Tempo</span></div>
            </div>
            <div class="crm-tile-track" style="height:4px;">
              <div class="crm-tile-fill" style="width:${Math.round(Math.min(100, (Number(k.overdue_count || 0) / Math.max(1, Number(k.customers_total || 1))) * 100))}%;"></div>
            </div>
            <div class="crm-tile-meta">Bln lalu: <b>${k.overdue_prev_count || 0}</b> akun &bull; Bln ini: <b>${k.overdue_current_count || 0}</b> akun</div>
          </button>

          <button type="button" class="crm-tile dash-kpi-tile" style="--tile-accent:#0284c7;--tile-soft:rgba(2,132,199,0.08);" onclick="App.navigate('bookings_ready')">
            <div class="crm-tile-top">
              <div class="crm-tile-left">
                <div class="crm-tile-icon">${EXEC_ICONS.pulse}</div>
                <span class="crm-tile-title">Antrean PSB Terbuka</span>
              </div>
              <span class="crm-tile-pill mono">Pipeline</span>
            </div>
            <div class="crm-tile-val-row">
              <div class="crm-tile-num">${k.open_bookings || 0}<span class="crm-tile-unit">Order</span></div>
            </div>
            <div class="crm-tile-track" style="height:4px;">
              <div class="crm-tile-fill" style="width:${Math.min(100, Number(k.open_bookings || 0) * 10)}%;background:#0284c7;"></div>
            </div>
            <div class="crm-tile-meta">Siap aktivasi: <b>${k.booking_stats?.installed_pending_activation || 0}</b> &bull; Terpasang: <b>${k.booking_stats?.activated || 0}</b></div>
          </button>

          <button type="button" class="crm-tile dash-kpi-tile" style="--tile-accent:#0f172a;--tile-soft:rgba(15,23,42,0.08);" onclick="App.navigate('tickets')">
            <div class="crm-tile-top">
              <div class="crm-tile-left">
                <div class="crm-tile-icon">${EXEC_ICONS.shield}</div>
                <span class="crm-tile-title">Kesehatan &amp; Tiket SLA</span>
              </div>
              <span class="crm-tile-pill mono" style="background:var(--emerald-soft);color:var(--emerald);">Skor ${healthPct}%</span>
            </div>
            <div class="crm-tile-val-row">
              <div class="crm-tile-num">${k.open_tickets}<span class="crm-tile-unit">Tiket Open</span></div>
            </div>
            <div class="crm-tile-track" style="height:4px;">
              <div class="crm-tile-fill" style="width:${healthPct}%;background:linear-gradient(90deg,#1e293b,#16654e);"></div>
            </div>
            <div class="crm-tile-meta">Cuti: <b>${k.customers_suspended || 0}</b> &bull; Gratis: <b>${k.customers_free || 0}</b></div>
          </button>
        </div>

        <div class="grid-12" style="margin-bottom:0;align-items:start;">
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
              <span class="badge badge-muted">🔒 Nominal Disembunyikan</span>
            </div>
          </div>

          <div style="display:flex;flex-direction:column;gap:16px;">
            <div class="card dash-card-accent">
              <div class="card-header" style="margin-bottom:10px;">
                <div>
                  <h3 class="card-title">Kontrol Cepat Operasional</h3>
                  <div class="card-subtitle">Antrean kerja wilayah &amp; tindakan harian</div>
                </div>
              </div>
              <div class="exec-action-list" style="margin-bottom:12px;">
                <button type="button" class="exec-action-row" onclick="App.navigate('bookings_ready')">
                  <span style="display:inline-flex;align-items:center;gap:8px;"><span>⚡</span><span>Antrean Siap Aktivasi PSB</span></span>
                  <span class="badge badge-info mono">${k.open_bookings || 0}</span>
                </button>
                <button type="button" class="exec-action-row" onclick="App.navigate('customers')">
                  <span style="display:inline-flex;align-items:center;gap:8px;"><span>📅</span><span>Menunggak dari Bulan Lalu</span></span>
                  <span class="badge ${Number(k.overdue_prev_count) > 0 ? 'badge-danger' : 'badge-muted'} mono">${k.overdue_prev_count || 0} Akun</span>
                </button>
                <button type="button" class="exec-action-row" onclick="App.navigate('customers')">
                  <span style="display:inline-flex;align-items:center;gap:8px;"><span>⏳</span><span>Lewat Jatuh Tempo Bulan Ini</span></span>
                  <span class="badge ${Number(k.overdue_current_count) > 0 ? 'badge-warning' : 'badge-muted'} mono">${k.overdue_current_count || 0} Akun</span>
                </button>
                <button type="button" class="exec-action-row" onclick="App.navigate('tickets')">
                  <span style="display:inline-flex;align-items:center;gap:8px;"><span>🛠</span><span>Tiket Gangguan SLA</span></span>
                  <span class="badge ${Number(k.open_tickets) > 0 ? 'badge-warning' : 'badge-muted'} mono">${k.open_tickets}</span>
                </button>
              </div>
            </div>

            <div class="card">
              <div class="card-header" style="margin-bottom:6px;">
                <div>
                  <h3 class="card-title">Traffic Layanan Aktif</h3>
                  <div class="card-subtitle">Estimasi throughput pelanggan online</div>
                </div>
              </div>
              <canvas id="liveTrafficCanvas"></canvas>
            </div>
          </div>
        </div>
      </div>
    `;
    requestAnimationFrame(() => {
      NexaCharts.renderDonutChart(document.getElementById('dashDonutCanvas'), pkgDist, 215);
      NexaCharts.renderLiveTrafficChart(document.getElementById('liveTrafficCanvas'), state.rxSeries, state.txSeries, 155);
    });
    return;
  }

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

        <button type="button" class="crm-tile dash-kpi-tile" style="--tile-accent:#0f172a;--tile-soft:rgba(15,23,42,0.08);" onclick="App.navigate('finance')">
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
          <div class="card-header" style="margin-bottom:12px;flex-wrap:wrap;gap:10px;">
            <div>
              <h3 class="card-title" style="display:flex;align-items:center;gap:8px;">
                <span>Pendapatan &amp; Proyeksi 3 Bulan</span>
              </h3>
              <div class="card-subtitle">Realisasi omzet lunas, beban operasional &bull; Arahkan kursor ke grafik untuk detail bulanan</div>
            </div>
            <div class="exec-legend" style="gap:8px;">
              <span class="exec-legend-pill"><i class="exec-dot" style="background:#0f172a;"></i>Omzet Lunas</span>
              <span class="exec-legend-pill"><i class="exec-dot" style="background:#e11d48;"></i>Beban Ops</span>
              <span class="exec-legend-pill" style="border-color:rgba(249,115,22,0.35);background:rgba(249,115,22,0.08);color:#c2410c;"><i class="exec-dot" style="background:#f97316;"></i>Proyeksi</span>
            </div>
          </div>
          <div class="exec-chart-summary">
            <div class="exec-sum-pill">
              <span class="exec-sum-lbl">Rata-rata Omzet</span>
              <b class="mono">${fmtRp(avgOmzet)}</b>
            </div>
            <div class="exec-sum-pill">
              <span class="exec-sum-lbl">Rata-rata Beban</span>
              <b class="mono" style="color:var(--rose);">${fmtRp(avgBeban)}</b>
            </div>
            <div class="exec-sum-pill" style="border-color:rgba(249,115,22,0.32);background:rgba(249,115,22,0.06);">
              <span class="exec-sum-lbl" style="color:#c2410c;">Proyeksi Bln Depan</span>
              <b class="mono" style="color:#ea580c;">${fmtRp(projRevNext)}</b>
            </div>
          </div>
          <div style="position:relative;margin-top:8px;">
            <canvas id="dashRevenueCanvas"></canvas>
          </div>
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
                <h3 class="card-title">Traffic Layanan Aktif</h3>
                <div class="card-subtitle">Estimasi throughput pelanggan online</div>
              </div>
            </div>
            <canvas id="liveTrafficCanvas"></canvas>
          </div>
        </div>
      </div>
    </div>
  `;

  requestAnimationFrame(() => {
    NexaCharts.renderRevenueChart(document.getElementById('dashRevenueCanvas'), d.revenue_chart, d.forecast_chart, 252);
    NexaCharts.renderDonutChart(document.getElementById('dashDonutCanvas'), pkgDist, 215);
    NexaCharts.renderLiveTrafficChart(document.getElementById('liveTrafficCanvas'), state.rxSeries, state.txSeries, 155);
  });
}

function setDashboardTxTab(tab) {
  _dashTxTab = tab;
  const el = document.getElementById('viewContainer');
  if (el) dashboard(el);
}

export const exportsMap = {
  dashboard,
  setDashboardTxTab,
};
