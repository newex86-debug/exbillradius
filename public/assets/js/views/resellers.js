import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=10.94';

// =========================================================================
// 18. RESELLER VOUCHER & LOKET BILLER HUB (ENTERPRISE POS & DEPOSIT ENGINE)
// =========================================================================
let _resellerTab = 'agents';
let _resellerFilter = { type: 'all', tier: 'all', status: 'all', q: '' };
let _resellerLedgerFilter = { reseller_id: '', tx_type: 'all', q: '' };
let _resellerCache = [];
let _resellerLedgerCache = [];
let _resellerSelectedBillerId = 0;
let _resellerSelectedVoucherId = 0;
let _resellerBillerBills = [];
let _resellerBillSearchQ = '';
let _resellerSelectedBill = null;
let _resellerLastReceipt = null;
let _resellerLastVoucherOrder = null;

function resellerTierBadge(tier) {
  const map = {
    platinum: '<span class="badge" style="background:rgba(168,85,247,0.18);color:#c084fc;border:1px solid rgba(168,85,247,0.4);">💎 PLATINUM</span>',
    gold:     '<span class="badge badge-warning">🏆 GOLD</span>',
    silver:   '<span class="badge badge-info">🥈 SILVER</span>',
    bronze:   '<span class="badge" style="background:rgba(217,119,6,0.15);color:#fbbf24;border:1px solid rgba(217,119,6,0.35);">🥉 BRONZE</span>',
  };
  return map[tier] || `<span class="badge">${esc(tier)}</span>`;
}

function resellerTypeBadge(type) {
  if (type === 'both') return '<span class="badge badge-success">🏪 Voucher &amp; Biller</span>';
  if (type === 'voucher') return '<span class="badge badge-info">🎫 Reseller Voucher</span>';
  return '<span class="badge badge-warning">🧾 Loket Biller</span>';
}

function resellerTxTypeBadge(txType) {
  const map = {
    topup:            '<span class="badge badge-success">💳 Top-up Deposit</span>',
    voucher_purchase: '<span class="badge badge-info">🎫 Order Voucher</span>',
    bill_payment:     '<span class="badge badge-warning">🧾 Bayar Tagihan</span>',
    settlement:       '<span class="badge badge-success">💵 Setoran Kasbon</span>',
    adjustment:       '<span class="badge">⚖ Koreksi Saldo</span>',
  };
  return map[txType] || `<span class="badge">${esc(txType)}</span>`;
}

async function resellers(el) {
  if (!state.cache.packages || !state.cache.packages.length) {
    try { const p = await api('packages'); state.cache.packages = p.data || []; } catch (_) {}
  }
  if (!state.cache.routers || !state.cache.routers.length) {
    try { const r = await api('noc'); state.cache.routers = (r.data && r.data.routers) || []; } catch (_) {}
  }
  if (!state.cache.pops || !state.cache.pops.length) {
    try { const pp = await api('pops'); state.cache.pops = pp.data || []; } catch (_) {}
  }

  const res = await api('resellers', {
    params: {
      type: _resellerFilter.type,
      tier: _resellerFilter.tier,
      status: _resellerFilter.status,
      q: _resellerFilter.q,
      ledger_reseller_id: _resellerLedgerFilter.reseller_id,
      ledger_type: _resellerLedgerFilter.tx_type,
      ledger_q: _resellerLedgerFilter.q,
    },
  });
  const d = res.data || {};
  const k = d.kpis || {};
  const agents = d.agents || [];
  const topups = d.topup_requests || [];
  const ledger = d.ledger || [];
  const leaderboard = d.leaderboard || [];
  _resellerCache = agents;
  _resellerLedgerCache = ledger;

  const badgePending = document.getElementById('badgePendingTopup');
  if (badgePending) {
    if ((k.pending_topups || 0) > 0) {
      badgePending.textContent = `${k.pending_topups} TOPUP`;
      badgePending.className = 'nav-pill danger';
    } else {
      badgePending.textContent = 'MITRA';
      badgePending.className = 'nav-pill gold';
    }
  }

  const activeBillers = agents.filter(a => a.status === 'active' && (a.agent_type === 'both' || a.agent_type === 'biller'));
  const activeVoucherAgents = agents.filter(a => a.status === 'active' && (a.agent_type === 'both' || a.agent_type === 'voucher'));
  if (!_resellerSelectedBillerId || !activeBillers.some(a => Number(a.id) === Number(_resellerSelectedBillerId))) {
    _resellerSelectedBillerId = activeBillers[0] ? activeBillers[0].id : 0;
  }
  if (!_resellerSelectedVoucherId || !activeVoucherAgents.some(a => Number(a.id) === Number(_resellerSelectedVoucherId))) {
    _resellerSelectedVoucherId = activeVoucherAgents[0] ? activeVoucherAgents[0].id : 0;
  }

  if (_resellerTab === 'biller' && !_resellerBillerBills.length) {
    try {
      const sr = await api('reseller_bill_search', { params: { q: '' } });
      _resellerBillerBills = sr.data || [];
    } catch (_) {}
  }

  const activeRslCnt = [
    Boolean(_resellerFilter.q),
    _resellerFilter.type !== 'all',
    _resellerFilter.tier !== 'all',
    _resellerFilter.status !== 'all',
  ].filter(Boolean).length;
  const activeRslLedgerCnt = [
    Boolean(_resellerLedgerFilter.q),
    Boolean(_resellerLedgerFilter.reseller_id),
    _resellerLedgerFilter.tx_type !== 'all',
  ].filter(Boolean).length;

  el.innerHTML = `
    <div class="fin-page">
      <!-- Unified Command Bar -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="fin-tab-pills">
            <button type="button" class="fin-tab-pill ${_resellerTab === 'agents' ? 'active' : ''}" onclick="Views.switchResellerTab('agents')">
              <span>Daftar Mitra</span><span class="fin-tab-cnt">${agents.length}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_resellerTab === 'biller' ? 'active' : ''}" onclick="Views.switchResellerTab('biller')">
              <span>Kasir Biller</span>
            </button>
            <button type="button" class="fin-tab-pill ${_resellerTab === 'voucher' ? 'active' : ''}" onclick="Views.switchResellerTab('voucher')">
              <span>Order Voucher</span>
            </button>
            <button type="button" class="fin-tab-pill ${_resellerTab === 'topups' ? 'active' : ''}" style="${_resellerTab !== 'topups' && (k.pending_topups || 0) > 0 ? 'color:var(--rose);' : ''}" onclick="Views.switchResellerTab('topups')">
              <span>Approval Top-up</span><span class="fin-tab-cnt">${k.pending_topups || 0}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_resellerTab === 'ledger' ? 'active' : ''}" onclick="Views.switchResellerTab('ledger')">
              <span>Mutasi Ledger</span>
            </button>
          </div>
          <div class="fin-cmd-actions">
            ${_resellerTab === 'agents' ? renderFinFilterToggle('rsl_agents', 'rslFilterPanel', 'rslFilterToggleBtn', 'rslQuickResetBtn', activeRslCnt, 'Views.resetResellerFilters()') : ''}
            ${_resellerTab === 'ledger' ? renderFinFilterToggle('rsl_ledger', 'rslLedgerFilterPanel', 'rslLedgerToggleBtn', 'rslLedgerQuickResetBtn', activeRslLedgerCnt, 'Views.resetResellerLedgerFilters()') : ''}
            <a class="btn btn-ghost btn-sm" href="reseller.php" target="_blank" title="Portal POS khusus Mitra Reseller &amp; Loket Biller">🌐 Portal Mitra ↗</a>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openResellerModal()">+ Daftar Mitra</button>
          </div>
        </div>
      </div>

      <!-- Compact 4 Executive KPIs -->
      ${renderFinKpis([
        {
          key: 'agents', tone: 'fin-tone-sky',
          title: 'Mitra Aktif', value: `${k.active_agents || 0} / ${k.total_agents || 0}`,
          pill: `${k.voucher_agents || 0} Vch • ${k.biller_agents || 0} Bill`,
          meta: 'Reseller Voucher & Loket Biller',
          onclick: "Views.switchResellerTab('agents')",
        },
        {
          key: 'deposit', tone: 'fin-tone-emerald',
          title: 'Total Deposit Mitra', value: fmtRp(k.total_deposit || 0),
          pill: Number(k.total_debt || 0) > 0 ? 'Kasbon' : 'Sehat', valStyle: 'color:var(--emerald);',
          meta: Number(k.total_debt || 0) > 0 ? `Piutang kasbon: ${fmtRp(k.total_debt)}` : '0 piutang kasbon aktif',
        },
        {
          key: 'turnover', tone: 'fin-tone-amber',
          title: 'Omzet Voucher & Biller', value: fmtRp((k.voucher_turnover || 0) + (k.biller_turnover || 0)),
          pill: 'Total',
          meta: `Voucher: ${fmtRp(k.voucher_turnover || 0)} • Biller: ${fmtRp(k.biller_turnover || 0)}`,
        },
        {
          key: 'topups', tone: (k.pending_topups || 0) > 0 ? 'fin-tone-rose' : 'fin-tone-violet',
          title: 'Komisi & Top-up', value: fmtRp(k.total_commission || 0),
          pill: `${k.pending_topups || 0} antrean`,
          meta: (k.pending_topups || 0) > 0 ? `${k.pending_topups} top-up menunggu ACC` : 'Semua top-up telah diproses',
          onclick: `Views.switchResellerTab('${(k.pending_topups || 0) > 0 ? 'topups' : 'ledger'}')`,
        },
      ], null, 4)}

      <!-- Main Workspace Card -->
      <div class="card" style="padding:14px 16px;">
        ${_resellerTab === 'agents' ? renderResellerAgentsTab(agents, leaderboard) : ''}
        ${_resellerTab === 'biller' ? renderResellerBillerTab(activeBillers) : ''}
        ${_resellerTab === 'voucher' ? renderResellerVoucherTab(activeVoucherAgents) : ''}
        ${_resellerTab === 'topups' ? renderResellerTopupsTab(topups) : ''}
        ${_resellerTab === 'ledger' ? renderResellerLedgerTab(ledger, agents) : ''}
      </div>
    </div>
  `;

  if (_resellerTab === 'voucher') {
    bindResellerVoucherOrderForm(activeVoucherAgents);
  }
  if (_resellerTab === 'biller') {
    bindResellerBillerCalculator(activeBillers);
  }
}

function renderResellerAgentsTab(agents, leaderboard) {
  const filterOpen = isFinFilterOpen('rsl_agents');
  const hasRslFilter = Boolean(_resellerFilter.q || _resellerFilter.type !== 'all' || _resellerFilter.tier !== 'all' || _resellerFilter.status !== 'all');
  return `
    ${leaderboard.length ? `
      <div style="margin-bottom:10px;padding:9px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <span style="font-size:10.5px;font-weight:800;letter-spacing:0.06em;color:var(--text-muted);text-transform:uppercase;">🏆 Top Mitra:</span>
        <div style="display:flex;gap:8px;flex-wrap:wrap;flex:1;">
          ${leaderboard.map((a, idx) => `
            <span style="display:inline-flex;align-items:center;gap:6px;padding:3px 9px;border-radius:8px;background:#fff;border:1px solid var(--border);font-size:11.5px;">
              <b class="mono" style="color:${idx === 0 ? 'var(--gold)' : '#0284c7'};">#${idx + 1}</b>
              <b>${esc(a.name)}</b>
              <span class="mono text-muted" style="font-size:10.5px;">${fmtRp(a.total_volume)}</span>
            </span>
          `).join('')}
        </div>
      </div>
    ` : ''}

    <div id="rslFilterPanel" class="fin-filter-panel ${filterOpen ? '' : 'is-hidden'}" style="border-top:none;padding-top:0;margin-bottom:12px;">
      <div class="fin-filter-grid">
        <div>
          <label class="fin-filter-lbl">Cari Mitra / Agen</label>
          <input id="rslFilterQ" class="input" placeholder="🔍 Kode agen, outlet, pemilik, WA, area..." value="${esc(_resellerFilter.q)}" onkeydown="if(event.key==='Enter')Views.applyResellerFilters()">
        </div>
        <div>
          <label class="fin-filter-lbl">Tipe Mitra</label>
          <select id="rslFilterType" class="input" onchange="Views.applyResellerFilters()">
            <option value="all" ${_resellerFilter.type === 'all' ? 'selected' : ''}>Semua Tipe Mitra</option>
            <option value="both" ${_resellerFilter.type === 'both' ? 'selected' : ''}>🏪 Voucher &amp; Biller</option>
            <option value="voucher" ${_resellerFilter.type === 'voucher' ? 'selected' : ''}>🎫 Reseller Voucher</option>
            <option value="biller" ${_resellerFilter.type === 'biller' ? 'selected' : ''}>🧾 Loket Biller</option>
          </select>
        </div>
        <div>
          <label class="fin-filter-lbl">Tier</label>
          <select id="rslFilterTier" class="input" onchange="Views.applyResellerFilters()">
            <option value="all" ${_resellerFilter.tier === 'all' ? 'selected' : ''}>Semua Tier</option>
            <option value="platinum" ${_resellerFilter.tier === 'platinum' ? 'selected' : ''}>💎 Platinum</option>
            <option value="gold" ${_resellerFilter.tier === 'gold' ? 'selected' : ''}>🏆 Gold</option>
            <option value="silver" ${_resellerFilter.tier === 'silver' ? 'selected' : ''}>🥈 Silver</option>
            <option value="bronze" ${_resellerFilter.tier === 'bronze' ? 'selected' : ''}>🥉 Bronze</option>
          </select>
        </div>
        <div>
          <label class="fin-filter-lbl">Status</label>
          <select id="rslFilterStatus" class="input" onchange="Views.applyResellerFilters()">
            <option value="all" ${_resellerFilter.status === 'all' ? 'selected' : ''}>Semua Status</option>
            <option value="active" ${_resellerFilter.status === 'active' ? 'selected' : ''}>Aktif</option>
            <option value="suspended" ${_resellerFilter.status === 'suspended' ? 'selected' : ''}>Suspended</option>
          </select>
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:6px;">
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyResellerFilters()">Terapkan</button>
        ${hasRslFilter ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetResellerFilters()">↺ Reset</button>` : ''}
      </div>
    </div>

    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Mitra &amp; Outlet</th>
            <th>Tipe &amp; Tier</th>
            <th>Saldo Deposit &amp; Kasbon</th>
            <th>Skema Komisi &amp; Fee</th>
            <th>Omzet &amp; Profit</th>
            <th>Status</th>
            <th class="text-right">Aksi Cepat</th>
          </tr>
        </thead>
        <tbody>
          ${agents.length ? agents.map(a => `
            <tr>
              <td>
                <div style="display:flex;align-items:center;gap:6px;">
                  <span class="mono" style="font-weight:800;color:var(--accent);font-size:12px;">${esc(a.code)}</span>
                  ${a.pop_code ? `<span class="badge" style="font-size:10px;padding:1px 6px;">${esc(a.pop_code)}</span>` : ''}
                </div>
                <div style="font-weight:700;font-size:13.5px;margin-top:2px;">${esc(a.name)}</div>
                <div class="text-muted" style="font-size:11px;">👤 ${esc(a.owner_name)} • 📞 ${esc(a.phone)}${a.area ? ` • 📍 ${esc(a.area)}` : ''}</div>
              </td>
              <td>
                <div style="margin-bottom:4px;">${resellerTypeBadge(a.agent_type)}</div>
                <div>${resellerTierBadge(a.tier)}</div>
              </td>
              <td>
                <div class="mono" style="font-weight:800;font-size:13.5px;color:${a.balance < 0 ? 'var(--rose)' : 'var(--emerald)'};">${fmtRp(a.balance)}</div>
                <div class="text-muted" style="font-size:11px;">Limit Kasbon: <span class="mono">${fmtRp(a.credit_limit)}</span></div>
                <div class="text-muted" style="font-size:10.5px;">Daya Beli: <b class="mono" style="color:var(--text-main);">${fmtRp(a.available_funds)}</b></div>
              </td>
              <td>
                <div style="font-size:11.5px;">🎫 Diskon Voucher: <b class="mono" style="color:var(--accent);">${a.voucher_discount_pct}%</b></div>
                <div style="font-size:11.5px;">🧾 Fee Biller: <b class="mono" style="color:var(--gold);">${a.biller_fee_type === 'percent' ? `${a.biller_fee_value}%` : fmtRp(a.biller_fee_value)}</b></div>
                <div class="text-muted" style="font-size:10.5px;">Adm Loket: ${fmtRp(a.biller_admin_charge)}/trx</div>
              </td>
              <td>
                <div class="mono" style="font-weight:700;">${fmtRp(a.total_volume)}</div>
                <div style="font-size:11px;color:var(--emerald);">Profit: <b class="mono">${fmtRp(a.commission_balance)}</b></div>
                <div class="text-muted" style="font-size:10.5px;">${a.voucher_orders} order • ${a.bill_count} tagihan</div>
              </td>
              <td>${statusBadge(a.status)}</td>
              <td class="text-right" style="white-space:nowrap;">
                <button class="btn btn-success btn-sm" onclick="Views.openResellerTopupModal(${a.id})" title="Top-up Deposit / Setoran Kasbon">+ Saldo</button>
                ${(a.agent_type === 'both' || a.agent_type === 'biller') && a.status === 'active' ? `<button class="btn btn-gold btn-sm" onclick="Views.jumpResellerBiller(${a.id})" title="Buka Loket Biller atas nama mitra ini">🧾</button>` : ''}
                ${(a.agent_type === 'both' || a.agent_type === 'voucher') && a.status === 'active' ? `<button class="btn btn-primary btn-sm" onclick="Views.jumpResellerVoucher(${a.id})" title="Order Batch Voucher potong saldo mitra">🎫</button>` : ''}
                <button class="btn btn-ghost btn-sm" onclick="Views.jumpResellerLedger(${a.id})" title="Lihat mutasi saldo">📒</button>
                <button class="btn btn-ghost btn-sm" onclick="Views.openResellerModalById(${a.id})" title="Edit profil &amp; PIN mitra">✎</button>
                <button class="btn ${a.status === 'active' ? 'btn-danger' : 'btn-success'} btn-sm" onclick="Views.toggleResellerStatus(${a.id}, '${escJs(a.name)}', '${escJs(a.status)}')" title="${a.status === 'active' ? 'Suspend mitra' : 'Aktifkan mitra'}">${a.status === 'active' ? '⏸' : '▶'}</button>
              </td>
            </tr>
          `).join('') : `<tr><td colspan="7" class="text-center text-muted" style="padding:36px;">Belum ada mitra yang cocok dengan filter.</td></tr>`}
        </tbody>
      </table>
    </div>
  `;
}

function renderResellerBillerTab(activeBillers) {
  if (!activeBillers.length) {
    return `<div class="text-center text-muted" style="padding:40px;">Belum ada mitra Loket Biller aktif. Daftarkan mitra dengan tipe <b>Voucher &amp; Biller</b> atau <b>Loket Biller</b> terlebih dahulu.</div>`;
  }
  const agent = activeBillers.find(a => Number(a.id) === Number(_resellerSelectedBillerId)) || activeBillers[0];

  return `
    ${_resellerLastReceipt ? `
      <div style="margin-bottom:14px;padding:12px 16px;border-radius:12px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.4);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <div>
          <div style="font-weight:800;color:var(--emerald);font-size:13.5px;">✓ Pembayaran Loket Berhasil — ${esc(_resellerLastReceipt.receipt_no)} (${esc(_resellerLastReceipt.tx_no)})</div>
          <div style="font-size:12px;color:var(--text-main);margin-top:2px;">
            Pelanggan: <b>${esc(_resellerLastReceipt.customer_name)}</b> (${esc(_resellerLastReceipt.invoice_no)}) • Total Kasir: <b class="mono">${fmtRp(_resellerLastReceipt.customer_total_cash)}</b> • Fee Biller: <b class="mono" style="color:var(--gold);">${fmtRp(_resellerLastReceipt.fee_earned)}</b>
            ${_resellerLastReceipt.unisolated ? ' • <span class="badge badge-success">⚡ UN-ISOLIR OTOMATIS</span>' : ''}
          </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <a class="btn btn-gold btn-sm" href="${esc(_resellerLastReceipt.print_biller_url)}" target="_blank">🖨 Struk Loket 58mm</a>
          <a class="btn btn-ghost btn-sm" href="${esc(_resellerLastReceipt.print_a4_url)}" target="_blank">📄 Invoice A4</a>
          <button class="btn btn-ghost btn-sm" onclick="Views.dismissResellerReceipt()">✕</button>
        </div>
      </div>
    ` : ''}

    <div class="grid-2" style="gap:16px;align-items:start;">
      <!-- Left: Agent Selector + Bill Search -->
      <div style="padding:14px;border-radius:14px;background:var(--bg-elevated);border:1px solid var(--border);">
        <div style="font-size:11px;font-weight:800;color:var(--accent);letter-spacing:0.07em;margin-bottom:10px;">1. PILIH LOKET BILLER &amp; CARI TAGIHAN PELANGGAN</div>
        <div class="form-group" style="margin-bottom:10px;">
          <label class="form-label">Loket Biller Aktif</label>
          <select id="billerAgentSel" class="input" onchange="Views.selectBillerAgent(this.value)">
            ${activeBillers.map(a => `<option value="${a.id}" ${Number(a.id) === Number(agent.id) ? 'selected' : ''}>${esc(a.code)} — ${esc(a.name)} (Saldo: ${fmtRp(a.balance)})</option>`).join('')}
          </select>
        </div>

        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:12px;">
          <div style="padding:8px 10px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.22);">
            <div style="font-size:10px;color:var(--text-muted);">Saldo Deposit</div>
            <div class="mono" style="font-weight:800;color:var(--emerald);font-size:13px;">${fmtRp(agent.balance)}</div>
          </div>
          <div style="padding:8px 10px;border-radius:10px;background:rgba(56,189,248,0.08);border:1px solid rgba(56,189,248,0.22);">
            <div style="font-size:10px;color:var(--text-muted);">Daya Beli (+Kasbon)</div>
            <div class="mono" style="font-weight:800;color:var(--accent);font-size:13px;">${fmtRp(agent.available_funds)}</div>
          </div>
          <div style="padding:8px 10px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.22);">
            <div style="font-size:10px;color:var(--text-muted);">Fee / Adm Loket</div>
            <div class="mono" style="font-weight:800;color:var(--gold);font-size:12px;">${agent.biller_fee_type === 'percent' ? `${agent.biller_fee_value}%` : fmtRp(agent.biller_fee_value)} / ${fmtRp(agent.biller_admin_charge)}</div>
          </div>
        </div>

        <div style="display:flex;gap:8px;margin-bottom:12px;">
          <input id="billerSearchInput" class="input" style="flex:1;padding:7px 11px;" value="${esc(_resellerBillSearchQ)}" placeholder="🔍 Ketik No Invoice, ID Pelanggan, Nama, WA, atau PPPoE..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.searchBillerBills();}">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.searchBillerBills()">Cari Tagihan</button>
        </div>

        <div id="billerSearchList" style="max-height:390px;overflow-y:auto;display:flex;flex-direction:column;gap:7px;">
          ${renderBillerBillCards(_resellerBillerBills)}
        </div>
      </div>

      <!-- Right: Smart Kasir Checkout Panel -->
      <div style="padding:16px;border-radius:14px;background:var(--bg-elevated);border:1px solid var(--border);">
        <div style="font-size:11px;font-weight:800;color:var(--gold);letter-spacing:0.07em;margin-bottom:10px;">2. KASIR PEMBAYARAN LOKET (POS REAL-TIME)</div>
        <div id="billerCheckoutBox">
          ${_resellerSelectedBill ? renderBillerCheckoutHtml(agent, _resellerSelectedBill) : `
            <div class="text-center text-muted" style="padding:52px 16px;border:1.5px dashed var(--border);border-radius:12px;">
              <div style="font-size:32px;margin-bottom:8px;">🧾</div>
              <div style="font-weight:700;color:var(--text-main);margin-bottom:4px;">Pilih Tagihan Pelanggan di Sebelah Kiri</div>
              <div style="font-size:12px;">Klik salah satu tagihan <b>Belum Lunas / Jatuh Tempo / Sebagian</b> untuk menghitung total bayar, kembalian kasir, fee biller, dan aktivasi otomatis.</div>
            </div>
          `}
        </div>
      </div>
    </div>
  `;
}

function renderBillerBillCards(bills) {
  if (!bills || !bills.length) {
    return `<div class="text-center text-muted" style="padding:28px;">Tidak ada tagihan belum lunas yang cocok dengan pencarian.</div>`;
  }
  return bills.map(b => {
    const sel = _resellerSelectedBill && Number(_resellerSelectedBill.id) === Number(b.id);
    return `
      <div onclick="Views.pickBillerBill(${b.id})" style="cursor:pointer;padding:10px 12px;border-radius:11px;border:1px solid ${sel ? 'var(--accent)' : 'var(--border)'};background:${sel ? 'var(--accent-soft)' : 'var(--bg-card)'};transition:all .15s;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <div>
            <span class="mono" style="font-weight:800;color:var(--accent);font-size:12px;">${esc(b.invoice_no)}</span>
            ${b.customer_status === 'isolated' ? '<span class="badge badge-danger" style="margin-left:4px;font-size:10px;padding:1px 6px;">TERISOLIR</span>' : ''}
          </div>
          ${statusBadge(b.status)}
        </div>
        <div style="display:flex;justify-content:space-between;align-items:flex-end;margin-top:4px;gap:8px;">
          <div>
            <div style="font-weight:700;font-size:13px;">${esc(b.full_name)} <span class="mono text-muted" style="font-size:11px;">(${esc(b.customer_code)})</span></div>
            <div class="text-muted" style="font-size:11px;">${esc(b.package_name || '-')} • Periode ${esc(b.billing_period)} • JT ${esc(b.due_date)}</div>
          </div>
          <div style="text-align:right;flex-shrink:0;">
            <div class="mono" style="font-weight:800;font-size:13.5px;color:var(--gold);">${fmtRp(b.remaining_amount)}</div>
            ${b.paid_amount > 0 ? `<div class="text-muted" style="font-size:10px;">Terbayar ${fmtRp(b.paid_amount)}</div>` : ''}
          </div>
        </div>
      </div>
    `;
  }).join('');
}

function renderBillerCheckoutHtml(agent, bill) {
  const rem = Number(bill.remaining_amount || 0);
  const adminCharge = Number(agent.biller_admin_charge || 0);
  return `
    <form id="billerPayForm">
      <div style="padding:12px;border-radius:11px;background:rgba(56,189,248,0.07);border:1px solid rgba(56,189,248,0.25);margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;">
          <span class="mono" style="font-weight:800;color:var(--accent);">${esc(bill.invoice_no)}</span>
          ${statusBadge(bill.status)}
        </div>
        <div style="font-weight:800;font-size:15px;margin-top:4px;">${esc(bill.full_name)}</div>
        <div class="text-muted" style="font-size:11.5px;">ID: ${esc(bill.customer_code)} • WA: ${esc(bill.phone || '-')} • ${esc(bill.package_name || '-')}</div>
        ${bill.customer_status === 'isolated' ? `<div style="margin-top:6px;font-size:11.5px;color:var(--emerald);font-weight:700;">⚡ Pelanggan sedang TERISOLIR — Pembayaran lunas akan otomatis membuka isolir MikroTik/RADIUS!</div>` : ''}
      </div>

      <div class="form-grid" style="margin-bottom:10px;">
        <div class="form-group">
          <label class="form-label">Nominal Bayar Tagihan (Rp)</label>
          <input class="input mono" type="number" id="billerPayAmount" min="1000" max="${Math.ceil(rem)}" value="${Math.round(rem)}" required>
          <div class="text-muted" style="font-size:10.5px;margin-top:3px;">Sisa tagihan: ${fmtRp(rem)} (bisa bayar penuh atau cicilan)</div>
        </div>
        <div class="form-group">
          <label class="form-label">Uang Tunai Diterima Kasir (Rp)</label>
          <input class="input mono" type="number" id="billerCashInput" min="0" step="1000" value="${Math.round(rem + adminCharge)}">
          <div style="display:flex;gap:4px;margin-top:4px;">
            <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" data-cash="exact">Uang Pas</button>
            <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" data-cash="round50">Bulat 50rb</button>
            <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" data-cash="round100">Bulat 100rb</button>
          </div>
        </div>
      </div>

      <div class="form-group" style="margin-bottom:12px;">
        <label class="form-label">Catatan Loket (Opsional)</label>
        <input class="input" id="billerPayNotes" placeholder="Mis. Titip bayar oleh keluarga / tunai lunas">
      </div>

      <div id="billerLiveSummary" style="padding:12px 14px;border-radius:11px;background:rgba(16,185,129,0.06);border:1px solid rgba(16,185,129,0.28);margin-bottom:12px;font-size:12.5px;line-height:1.7;"></div>

      <button type="submit" id="billerPayBtn" class="btn btn-primary" style="width:100%;height:42px;font-size:13.5px;font-weight:800;">⚡ Proses Pembayaran &amp; Cetak Struk Loket</button>
    </form>
  `;
}

function bindResellerBillerCalculator(activeBillers) {
  const form = document.getElementById('billerPayForm');
  if (!form || !_resellerSelectedBill) return;
  const agent = activeBillers.find(a => Number(a.id) === Number(_resellerSelectedBillerId)) || activeBillers[0];
  if (!agent) return;

  const elPay = document.getElementById('billerPayAmount');
  const elCash = document.getElementById('billerCashInput');
  const elSum = document.getElementById('billerLiveSummary');
  const elBtn = document.getElementById('billerPayBtn');

  const recalc = () => {
    const payAmt = Math.max(0, Number(elPay.value || 0));
    const adminFee = Number(agent.biller_admin_charge || 0);
    const totalCust = payAmt + adminFee;
    const cashIn = Math.max(0, Number(elCash.value || 0));
    const change = cashIn - totalCust;
    const feeEarned = agent.biller_fee_type === 'percent'
      ? Math.round(payAmt * (Number(agent.biller_fee_value || 0) / 100))
      : Math.round(Number(agent.biller_fee_value || 0));
    const netDebit = Math.max(0, payAmt - feeEarned);
    const canPay = netDebit <= Number(agent.available_funds || 0) + 0.01;

    elSum.innerHTML = `
      <div style="display:flex;justify-content:space-between;"><span class="text-muted">Tagihan Internet:</span><span class="mono">${fmtRp(payAmt)}</span></div>
      <div style="display:flex;justify-content:space-between;"><span class="text-muted">Biaya Admin Loket:</span><span class="mono">${fmtRp(adminFee)}</span></div>
      <div style="display:flex;justify-content:space-between;font-weight:800;font-size:14px;border-top:1px dashed var(--border);margin-top:4px;padding-top:4px;">
        <span>Total Bayar Pelanggan:</span><span class="mono" style="color:var(--gold);">${fmtRp(totalCust)}</span>
      </div>
      <div style="display:flex;justify-content:space-between;">
        <span class="text-muted">Kembalian Kasir:</span>
        <span class="mono" style="font-weight:800;color:${change < 0 ? 'var(--rose)' : 'var(--emerald)'};">${change < 0 ? 'Kurang ' + fmtRp(Math.abs(change)) : fmtRp(change)}</span>
      </div>
      <div style="border-top:1px solid var(--border);margin-top:6px;padding-top:6px;font-size:11.5px;">
        <div style="display:flex;justify-content:space-between;"><span class="text-muted">Fee / Profit Biller:</span><span class="mono" style="color:var(--emerald);font-weight:700;">+ ${fmtRp(feeEarned)}</span></div>
        <div style="display:flex;justify-content:space-between;"><span class="text-muted">Net Potong Saldo Deposit:</span><span class="mono" style="font-weight:700;color:${canPay ? 'var(--accent)' : 'var(--rose)'};">- ${fmtRp(netDebit)}</span></div>
        ${!canPay ? `<div style="color:var(--rose);font-weight:700;margin-top:4px;">⚠ Saldo + Limit Kasbon tidak cukup (tersedia ${fmtRp(agent.available_funds)}). Lakukan Top-up terlebih dahulu.</div>` : ''}
      </div>
    `;
    if (elBtn) elBtn.disabled = !canPay || payAmt <= 0;
  };

  elPay.addEventListener('input', () => {
    elCash.value = Math.round(Number(elPay.value || 0) + Number(agent.biller_admin_charge || 0));
    recalc();
  });
  elCash.addEventListener('input', recalc);
  form.querySelectorAll('[data-cash]').forEach(btn => btn.addEventListener('click', () => {
    const totalCust = Math.max(0, Number(elPay.value || 0)) + Number(agent.biller_admin_charge || 0);
    if (btn.dataset.cash === 'exact') elCash.value = Math.round(totalCust);
    else if (btn.dataset.cash === 'round50') elCash.value = Math.ceil(totalCust / 50000) * 50000;
    else if (btn.dataset.cash === 'round100') elCash.value = Math.ceil(totalCust / 100000) * 100000;
    recalc();
  }));

  recalc();

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (elBtn) { elBtn.disabled = true; elBtn.textContent = '⏳ Memproses Pembayaran & Aktivasi...'; }
    try {
      const res = await api('reseller_bill_pay', {
        method: 'POST',
        body: {
          reseller_id: agent.id,
          invoice_id: _resellerSelectedBill.id,
          pay_amount: Number(elPay.value || 0),
          notes: document.getElementById('billerPayNotes')?.value || '',
        },
      });
      _resellerLastReceipt = res.data;
      _resellerSelectedBill = null;
      const sr = await api('reseller_bill_search', { params: { q: document.getElementById('billerSearchInput')?.value || '' } });
      _resellerBillerBills = sr.data || [];
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) resellers(vc);
    } catch (err) {
      toast(err.message, 'error');
      if (elBtn) { elBtn.disabled = false; elBtn.textContent = '⚡ Proses Pembayaran & Cetak Struk Loket'; }
    }
  });
}

function renderResellerVoucherTab(activeVoucherAgents) {
  if (!activeVoucherAgents.length) {
    return `<div class="text-center text-muted" style="padding:40px;">Belum ada Mitra Reseller Voucher aktif.</div>`;
  }
  const agent = activeVoucherAgents.find(a => Number(a.id) === Number(_resellerSelectedVoucherId)) || activeVoucherAgents[0];
  const allPkgs = state.cache.packages || [];
  const hsPkgs = allPkgs.filter(p => p.category === 'hotspot');
  const pkgOptions = hsPkgs.length ? hsPkgs : allPkgs;
  const routers = state.cache.routers || [];
  const firstPkg = pkgOptions[0] || { id: 0, name: 'Hotspot 24 Jam', price: 5000, validity_days: 1, validity_unit: 'days', shared_users: 1 };
  const defHours = firstPkg.validity_unit === 'hours' ? Number(firstPkg.validity_days || 24) : Number(firstPkg.validity_days || 1) * 24;

  return `
    ${_resellerLastVoucherOrder ? `
      <div style="margin-bottom:14px;padding:12px 16px;border-radius:12px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.4);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <div>
          <div style="font-weight:800;color:var(--emerald);font-size:13.5px;">✓ Batch Voucher Mitra Berhasil — ${esc(_resellerLastVoucherOrder.batch_code)} (${_resellerLastVoucherOrder.count} Lembar)</div>
          <div style="font-size:12px;margin-top:2px;">
            Net Potong Saldo: <b class="mono">${fmtRp(_resellerLastVoucherOrder.net_debit)}</b> • Komisi Mitra: <b class="mono" style="color:var(--gold);">${fmtRp(_resellerLastVoucherOrder.commission_earned)}</b> • Sisa Saldo: <b class="mono">${fmtRp(_resellerLastVoucherOrder.balance_after)}</b>
          </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <a class="btn btn-gold btn-sm" href="${esc(_resellerLastVoucherOrder.print_url_3)}" target="_blank">🖨 Cetak 3-Kolom</a>
          <a class="btn btn-primary btn-sm" href="${esc(_resellerLastVoucherOrder.print_url_4)}" target="_blank">🖨 Cetak 4-Kolom Hemat</a>
          <button class="btn btn-ghost btn-sm" onclick="Views.dismissResellerVoucherOrder()">✕</button>
        </div>
      </div>
    ` : ''}

    <form id="rslVoucherOrderForm">
      <div class="grid-2" style="gap:16px;align-items:start;">
        <div style="padding:14px;border-radius:14px;background:var(--bg-elevated);border:1px solid var(--border);">
          <div style="font-size:11px;font-weight:800;color:var(--accent);letter-spacing:0.07em;margin-bottom:10px;">1. PILIH MITRA RESELLER &amp; PAKET HOTSPOT</div>
          <div class="form-group">
            <label class="form-label">Mitra Reseller Voucher *</label>
            <select class="input" name="reseller_id" id="rvoAgent">
              ${activeVoucherAgents.map(a => `<option value="${a.id}" ${Number(a.id) === Number(agent.id) ? 'selected' : ''}>${esc(a.code)} — ${esc(a.name)} (Saldo: ${fmtRp(a.balance)} • Diskon ${a.voucher_discount_pct}%)</option>`).join('')}
            </select>
          </div>
          <div class="form-grid">
            <div class="form-group">
              <label class="form-label">Paket Hotspot *</label>
              <select class="input" name="package_id" id="rvoPkg">
                ${pkgOptions.map(p => `<option value="${p.id}">${esc(p.name)} — ${fmtRp(p.price)}</option>`).join('')}
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Router Hotspot (NAS)</label>
              <select class="input" name="router_id" id="rvoRouter">
                ${routers.map(r => `<option value="${r.id}">${esc(r.name)}</option>`).join('')}
              </select>
            </div>
            <div class="form-group">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
                <label class="form-label" style="margin:0;">Jumlah (1–500)</label>
                <div style="display:flex;gap:3px;">
                  ${[12, 24, 50, 100].map(q => `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10.5px;" data-rvoqty="${q}">${q}</button>`).join('')}
                </div>
              </div>
              <input class="input mono" type="number" min="1" max="500" name="qty" id="rvoQty" value="24" required>
            </div>
            <div class="form-group">
              <label class="form-label">Harga Jual / Lembar (Rp)</label>
              <input class="input mono" type="number" min="0" step="500" name="price" id="rvoPrice" value="${Math.round(Number(firstPkg.price || 5000))}">
            </div>
            <div class="form-group">
              <label class="form-label">Mode Login</label>
              <select class="input" name="user_mode" id="rvoUserMode">
                <option value="same">🎫 Kode Voucher (User = Pass)</option>
                <option value="separate">🔐 User &amp; Pass Terpisah</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Format Karakter</label>
              <select class="input" name="char_mode" id="rvoCharMode">
                <option value="alnum_upper">Huruf+Angka Anti-Rancu</option>
                <option value="digits_only">Angka Saja (0-9)</option>
                <option value="alpha_lower">Huruf Kecil</option>
                <option value="alnum_lower">Huruf Kecil + Angka</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Prefix &amp; Panjang Kode</label>
              <div style="display:grid;grid-template-columns:1fr 80px;gap:6px;">
                <input class="input mono" name="prefix" id="rvoPrefix" value="VB" maxlength="6" placeholder="Prefix">
                <input class="input mono" type="number" min="4" max="10" name="code_length" id="rvoLen" value="6">
              </div>
            </div>
            <div class="form-group">
              <label class="form-label">Masa Aktif (Jam) &amp; Kuota (MB)</label>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
                <input class="input mono" type="number" min="1" max="8760" name="validity_hours" id="rvoHours" value="${defHours}" title="Jam">
                <input class="input mono" type="number" min="0" step="256" name="quota_mb" id="rvoQuota" value="0" title="0 = Unlimited">
              </div>
            </div>
          </div>
        </div>

        <div style="padding:16px;border-radius:14px;background:rgba(16,185,129,0.05);border:1px solid rgba(16,185,129,0.28);">
          <div style="font-size:11px;font-weight:800;color:var(--emerald);letter-spacing:0.07em;margin-bottom:10px;">2. KALKULATOR MODAL, PROFIT MITRA &amp; POTONG SALDO</div>
          <div id="rvoSummary" style="font-size:13px;line-height:1.8;margin-bottom:14px;"></div>
          <label style="display:flex;align-items:center;gap:8px;font-size:12px;margin-bottom:12px;cursor:pointer;">
            <input type="checkbox" id="rvoAutoPrint" checked>
            <span>🖨 Langsung buka halaman cetak kartu 4-Kolom Hemat setelah order</span>
          </label>
          <button type="submit" id="rvoSubmitBtn" class="btn btn-primary" style="width:100%;height:42px;font-size:13.5px;font-weight:800;">⚡ Proses Order &amp; Potong Saldo Mitra</button>
        </div>
      </div>
    </form>
  `;
}

function bindResellerVoucherOrderForm(activeVoucherAgents) {
  const form = document.getElementById('rslVoucherOrderForm');
  if (!form) return;
  const allPkgs = state.cache.packages || [];
  const elAgent = document.getElementById('rvoAgent');
  const elPkg = document.getElementById('rvoPkg');
  const elQty = document.getElementById('rvoQty');
  const elPrice = document.getElementById('rvoPrice');
  const elHours = document.getElementById('rvoHours');
  const elSum = document.getElementById('rvoSummary');
  const elBtn = document.getElementById('rvoSubmitBtn');

  const recalc = () => {
    const agent = activeVoucherAgents.find(a => Number(a.id) === Number(elAgent.value)) || activeVoucherAgents[0];
    if (!agent) return;
    _resellerSelectedVoucherId = agent.id;
    const qty = Math.max(1, Math.min(500, Number(elQty.value || 1)));
    const price = Math.max(0, Number(elPrice.value || 0));
    const discPct = Number(agent.voucher_discount_pct || 0);
    const gross = Math.round(qty * price);
    const comm = Math.round(gross * (discPct / 100));
    const net = gross - comm;
    const balAfter = Number(agent.balance || 0) - net;
    const canBuy = net <= Number(agent.available_funds || 0) + 0.01;

    elSum.innerHTML = `
      <div style="display:flex;justify-content:space-between;"><span class="text-muted">Mitra Terpilih:</span><b>${esc(agent.name)} (${esc(agent.code)})</b></div>
      <div style="display:flex;justify-content:space-between;"><span class="text-muted">Saldo Deposit / Daya Beli:</span><span class="mono">${fmtRp(agent.balance)} / <b>${fmtRp(agent.available_funds)}</b></span></div>
      <div style="border-top:1px dashed var(--border);margin:6px 0;"></div>
      <div style="display:flex;justify-content:space-between;"><span class="text-muted">Nilai Jual Bruto (${qty} × ${fmtRp(price)}):</span><span class="mono">${fmtRp(gross)}</span></div>
      <div style="display:flex;justify-content:space-between;"><span class="text-muted">Diskon / Profit Mitra (${discPct}%):</span><span class="mono" style="color:var(--gold);font-weight:700;">- ${fmtRp(comm)}</span></div>
      <div style="display:flex;justify-content:space-between;font-size:15px;font-weight:800;margin-top:4px;">
        <span>Net Potong Saldo Mitra:</span><span class="mono" style="color:${canBuy ? 'var(--emerald)' : 'var(--rose)'};">${fmtRp(net)}</span>
      </div>
      <div style="display:flex;justify-content:space-between;font-size:12px;margin-top:4px;">
        <span class="text-muted">Estimasi Saldo Setelah Order:</span>
        <span class="mono" style="font-weight:700;color:${balAfter < 0 ? 'var(--gold)' : 'var(--accent)'};">${fmtRp(balAfter)}${balAfter < 0 ? ' (Pakai Limit Kasbon)' : ''}</span>
      </div>
      ${!canBuy ? `<div style="margin-top:8px;padding:8px 10px;border-radius:8px;background:rgba(244,63,94,0.12);color:var(--rose);font-size:12px;font-weight:700;">⚠ Daya beli mitra tidak cukup! Kurang ${fmtRp(net - Number(agent.available_funds || 0))}.</div>` : ''}
    `;
    if (elBtn) elBtn.disabled = !canBuy;
  };

  elPkg.addEventListener('change', () => {
    const pkg = allPkgs.find(p => Number(p.id) === Number(elPkg.value));
    if (pkg) {
      elPrice.value = Math.round(Number(pkg.price || 0));
      elHours.value = pkg.validity_unit === 'hours' ? Number(pkg.validity_days || 1) : Number(pkg.validity_days || 1) * 24;
    }
    recalc();
  });
  form.querySelectorAll('input, select').forEach(i => { i.addEventListener('input', recalc); i.addEventListener('change', recalc); });
  form.querySelectorAll('[data-rvoqty]').forEach(b => b.addEventListener('click', () => { elQty.value = b.dataset.rvoqty; recalc(); }));
  recalc();

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (elBtn) { elBtn.disabled = true; elBtn.textContent = '⏳ Generate Voucher & Sync FreeRADIUS...'; }
    try {
      const body = Object.fromEntries(new FormData(e.target).entries());
      const autoPrint = document.getElementById('rvoAutoPrint')?.checked;
      const res = await api('reseller_buy_voucher', { method: 'POST', body });
      _resellerLastVoucherOrder = res.data;
      toast(res.message, 'success');
      if (autoPrint && res.data && res.data.print_url_4) {
        window.open(res.data.print_url_4, '_blank');
      }
      const vc = document.getElementById('viewContainer');
      if (vc) resellers(vc);
    } catch (err) {
      toast(err.message, 'error');
      if (elBtn) { elBtn.disabled = false; elBtn.textContent = '⚡ Proses Order & Potong Saldo Mitra'; }
    }
  });
}

function renderResellerTopupsTab(topups) {
  return `
    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>No Pengajuan &amp; Waktu</th>
            <th>Mitra &amp; Saldo Saat Ini</th>
            <th>Nominal Top-up</th>
            <th>Rekening Tujuan &amp; Pengirim</th>
            <th>Status</th>
            <th class="text-right">Approval</th>
          </tr>
        </thead>
        <tbody>
          ${topups.length ? topups.map(t => `
            <tr>
              <td>
                <div class="mono" style="font-weight:800;color:var(--accent);">${esc(t.request_no)}</div>
                <div class="text-muted" style="font-size:11px;">${esc(String(t.created_at || '').slice(0, 16))}</div>
              </td>
              <td>
                <div style="font-weight:700;">${esc(t.reseller_name)} <span class="mono text-muted" style="font-size:11px;">(${esc(t.reseller_code)})</span></div>
                <div class="text-muted" style="font-size:11px;">Saldo kini: <b class="mono">${fmtRp(t.current_balance)}</b> • 📞 ${esc(t.phone || '-')}</div>
              </td>
              <td class="mono" style="font-weight:800;font-size:14px;color:var(--emerald);">${fmtRp(t.amount)}</td>
              <td>
                <div style="font-weight:600;font-size:12.5px;">${esc(t.bank_channel || '-')}</div>
                <div class="text-muted" style="font-size:11px;">Pengirim: ${esc(t.sender_name || '-')}${t.transfer_note ? ` • 📝 ${esc(t.transfer_note)}` : ''}</div>
              </td>
              <td>
                ${statusBadge(t.status)}
                ${t.reviewed_by ? `<div class="text-muted" style="font-size:10.5px;margin-top:2px;">oleh ${esc(t.reviewed_by)}</div>` : ''}
              </td>
              <td class="text-right" style="white-space:nowrap;">
                ${t.status === 'pending' ? `
                  <button class="btn btn-success btn-sm" onclick="Views.reviewResellerTopup(${t.id}, 'approve', '${escJs(t.request_no)}')">✓ Setujui &amp; Kredit</button>
                  <button class="btn btn-danger btn-sm" onclick="Views.reviewResellerTopup(${t.id}, 'reject', '${escJs(t.request_no)}')">✕ Tolak</button>
                ` : '<span class="text-muted" style="font-size:11.5px;">Selesai</span>'}
              </td>
            </tr>
          `).join('') : `<tr><td colspan="6" class="text-center text-muted" style="padding:36px;">Belum ada pengajuan top-up dari Portal Mitra.</td></tr>`}
        </tbody>
      </table>
    </div>
  `;
}

function renderResellerLedgerTab(ledger, agents) {
  const filterOpen = isFinFilterOpen('rsl_ledger');
  const hasLedgerFilter = Boolean(_resellerLedgerFilter.q || _resellerLedgerFilter.reseller_id || _resellerLedgerFilter.tx_type !== 'all');
  return `
    <div id="rslLedgerFilterPanel" class="fin-filter-panel ${filterOpen ? '' : 'is-hidden'}" style="border-top:none;padding-top:0;margin-bottom:12px;">
      <div class="fin-filter-grid">
        <div>
          <label class="fin-filter-lbl">Cari No Ref / Invoice / Batch</label>
          <input id="rslLedgerQ" class="input" placeholder="🔍 Cari No Ref, Invoice, Batch, Pelanggan..." value="${esc(_resellerLedgerFilter.q)}" onkeydown="if(event.key==='Enter')Views.applyResellerLedgerFilters()">
        </div>
        <div>
          <label class="fin-filter-lbl">Mitra</label>
          <select id="rslLedgerAgent" class="input" onchange="Views.applyResellerLedgerFilters()">
            <option value="">Semua Mitra</option>
            ${agents.map(a => `<option value="${a.id}" ${String(_resellerLedgerFilter.reseller_id) === String(a.id) ? 'selected' : ''}>${esc(a.code)} — ${esc(a.name)}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="fin-filter-lbl">Jenis Mutasi</label>
          <select id="rslLedgerType" class="input" onchange="Views.applyResellerLedgerFilters()">
            <option value="all" ${_resellerLedgerFilter.tx_type === 'all' ? 'selected' : ''}>Semua Jenis Mutasi</option>
            <option value="topup" ${_resellerLedgerFilter.tx_type === 'topup' ? 'selected' : ''}>💳 Top-up Deposit</option>
            <option value="voucher_purchase" ${_resellerLedgerFilter.tx_type === 'voucher_purchase' ? 'selected' : ''}>🎫 Order Voucher</option>
            <option value="bill_payment" ${_resellerLedgerFilter.tx_type === 'bill_payment' ? 'selected' : ''}>🧾 Bayar Tagihan Biller</option>
            <option value="settlement" ${_resellerLedgerFilter.tx_type === 'settlement' ? 'selected' : ''}>💵 Setoran Kasbon</option>
            <option value="adjustment" ${_resellerLedgerFilter.tx_type === 'adjustment' ? 'selected' : ''}>⚖ Koreksi Saldo</option>
          </select>
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:6px;flex-wrap:wrap;">
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyResellerLedgerFilters()">Terapkan</button>
        ${hasLedgerFilter ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetResellerLedgerFilters()">↺ Reset</button>` : ''}
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.exportResellerLedgerCsv()">⬇ Ekspor CSV</button>
      </div>
    </div>

    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>No Transaksi &amp; Waktu</th>
            <th>Mitra</th>
            <th>Jenis &amp; Referensi</th>
            <th>Bruto / Komisi</th>
            <th>Net Mutasi</th>
            <th>Saldo Awal → Akhir</th>
            <th class="text-right">Cetak</th>
          </tr>
        </thead>
        <tbody>
          ${ledger.length ? ledger.map(t => {
            const isCredit = t.direction === 'credit';
            return `
              <tr>
                <td>
                  <div class="mono" style="font-weight:800;color:var(--accent);font-size:12px;">${esc(t.tx_no)}</div>
                  <div class="text-muted" style="font-size:11px;">${esc(String(t.created_at || '').slice(0, 16))}</div>
                </td>
                <td>
                  <div style="font-weight:700;">${esc(t.reseller_name)}</div>
                  <div class="mono text-muted" style="font-size:10.5px;">${esc(t.reseller_code)} • ${esc(t.created_by || '-')}</div>
                </td>
                <td>
                  <div style="margin-bottom:3px;">${resellerTxTypeBadge(t.tx_type)}</div>
                  <div class="text-muted" style="font-size:11px;">
                    ${t.reference_code ? `<span class="mono">${esc(t.reference_code)}</span>` : ''}
                    ${t.customer_name ? ` • Plg: <b>${esc(t.customer_name)}</b>` : ''}
                  </div>
                  ${t.notes ? `<div class="text-muted" style="font-size:10.5px;">${esc(t.notes)}</div>` : ''}
                </td>
                <td>
                  <div class="mono" style="font-size:12px;">${fmtRp(t.gross_amount)}</div>
                  ${Number(t.commission_amount || 0) > 0 ? `<div class="mono" style="font-size:11px;color:var(--gold);">Komisi: ${fmtRp(t.commission_amount)}</div>` : ''}
                </td>
                <td class="mono" style="font-weight:800;font-size:13px;color:${isCredit ? 'var(--emerald)' : 'var(--rose)'};">
                  ${isCredit ? '+' : '-'} ${fmtRp(t.net_amount)}
                </td>
                <td>
                  <div class="mono text-muted" style="font-size:11px;">${fmtRp(t.balance_before)} →</div>
                  <div class="mono" style="font-weight:700;font-size:12.5px;">${fmtRp(t.balance_after)}</div>
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  ${t.tx_type === 'bill_payment' ? `<a class="btn btn-gold btn-sm" href="print.php?type=biller_receipt&tx_no=${encodeURIComponent(t.tx_no)}" target="_blank">🖨 Struk</a>` : ''}
                  ${t.tx_type === 'voucher_purchase' && t.reference_code ? `<a class="btn btn-ghost btn-sm" href="print.php?type=vouchers&batch=${encodeURIComponent(t.reference_code)}&cols=4" target="_blank">🖨 Kartu</a>` : ''}
                </td>
              </tr>
            `;
          }).join('') : `<tr><td colspan="7" class="text-center text-muted" style="padding:36px;">Belum ada mutasi saldo yang cocok.</td></tr>`}
        </tbody>
      </table>
    </div>
  `;
}

function switchResellerTab(tab) {
  _resellerTab = tab;
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function applyResellerFilters() {
  _resellerFilter = {
    q: (document.getElementById('rslFilterQ')?.value || '').trim(),
    type: document.getElementById('rslFilterType')?.value || 'all',
    tier: document.getElementById('rslFilterTier')?.value || 'all',
    status: document.getElementById('rslFilterStatus')?.value || 'all',
  };
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function resetResellerFilters() {
  _resellerFilter = { type: 'all', tier: 'all', status: 'all', q: '' };
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function applyResellerLedgerFilters() {
  _resellerLedgerFilter = {
    q: (document.getElementById('rslLedgerQ')?.value || '').trim(),
    reseller_id: document.getElementById('rslLedgerAgent')?.value || '',
    tx_type: document.getElementById('rslLedgerType')?.value || 'all',
  };
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function resetResellerLedgerFilters() {
  _resellerLedgerFilter = { reseller_id: '', tx_type: 'all', q: '' };
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function jumpResellerBiller(id) {
  _resellerSelectedBillerId = id;
  _resellerSelectedBill = null;
  _resellerTab = 'biller';
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function jumpResellerVoucher(id) {
  _resellerSelectedVoucherId = id;
  _resellerTab = 'voucher';
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function jumpResellerLedger(id) {
  _resellerLedgerFilter = { ..._resellerLedgerFilter, reseller_id: String(id) };
  _resellerTab = 'ledger';
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function selectBillerAgent(id) {
  _resellerSelectedBillerId = Number(id);
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

async function searchBillerBills() {
  const q = (document.getElementById('billerSearchInput')?.value || '').trim();
  _resellerBillSearchQ = q;
  try {
    const res = await api('reseller_bill_search', { params: { q } });
    _resellerBillerBills = res.data || [];
    const list = document.getElementById('billerSearchList');
    if (list) list.innerHTML = renderBillerBillCards(_resellerBillerBills);
  } catch (err) { toast(err.message, 'error'); }
}

function pickBillerBill(invoiceId) {
  _resellerSelectedBill = _resellerBillerBills.find(b => Number(b.id) === Number(invoiceId)) || null;
  const list = document.getElementById('billerSearchList');
  if (list) list.innerHTML = renderBillerBillCards(_resellerBillerBills);
  const activeBillers = _resellerCache.filter(a => a.status === 'active' && (a.agent_type === 'both' || a.agent_type === 'biller'));
  const agent = activeBillers.find(a => Number(a.id) === Number(_resellerSelectedBillerId)) || activeBillers[0];
  const box = document.getElementById('billerCheckoutBox');
  if (box && agent && _resellerSelectedBill) {
    box.innerHTML = renderBillerCheckoutHtml(agent, _resellerSelectedBill);
    bindResellerBillerCalculator(activeBillers);
  }
}

function dismissResellerReceipt() {
  _resellerLastReceipt = null;
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

function dismissResellerVoucherOrder() {
  _resellerLastVoucherOrder = null;
  const vc = document.getElementById('viewContainer');
  if (vc) resellers(vc);
}

async function openResellerModal(existing = null) {
  if (!state.cache.pops || !state.cache.pops.length) {
    try { const pp = await api('pops'); state.cache.pops = pp.data || []; } catch (_) {}
  }
  const pops = state.cache.pops || [];
  const e = existing || {};
  const isEdit = !!e.id;

  openModal(isEdit ? `✎ Edit Mitra — ${e.code}` : '🏪 Daftarkan Mitra Reseller & Biller Baru', `
    <form id="resellerForm">
      ${isEdit ? `<input type="hidden" name="id" value="${e.id}">` : ''}

      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding:8px 12px;border-radius:10px;background:rgba(56,189,248,0.06);border:1px solid rgba(56,189,248,0.2);margin-bottom:14px;">
        <span style="font-size:11px;font-weight:800;color:var(--accent);">✦ PRESET TIER:</span>
        <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" data-rtier="bronze">🥉 Bronze (10% • Fee 2rb)</button>
        <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" data-rtier="silver">🥈 Silver (12% • Fee 2.5rb)</button>
        <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" data-rtier="gold">🏆 Gold (15% • Fee 2.5rb • Limit 500rb)</button>
        <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" data-rtier="platinum">💎 Platinum (18% • Fee 3rb • Limit 1jt)</button>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Nama Outlet / Loket *</label>
          <input class="input" name="name" value="${esc(e.name || '')}" placeholder="Contoh: Warung Kopi Barokah / Loket PPOB Maju" required>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Pemilik / Penanggung Jawab *</label>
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
          <label class="form-label">Tipe Hak Akses Mitra</label>
          <select class="input" name="agent_type" id="rfAgentType">
            <option value="both" ${(e.agent_type || 'both') === 'both' ? 'selected' : ''}>🏪 Reseller Voucher &amp; Loket Biller (Lengkap)</option>
            <option value="voucher" ${e.agent_type === 'voucher' ? 'selected' : ''}>🎫 Khusus Reseller Voucher Hotspot</option>
            <option value="biller" ${e.agent_type === 'biller' ? 'selected' : ''}>🧾 Khusus Loket Biller Pembayaran Tagihan</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Tier Kemitraan</label>
          <select class="input" name="tier" id="rfTier">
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
          <input class="input mono" type="number" step="0.5" min="0" max="50" name="voucher_discount_pct" id="rfVDisc" value="${e.voucher_discount_pct ?? 15}">
        </div>
        <div class="form-group">
          <label class="form-label">Limit Kasbon / Piutang (Rp)</label>
          <input class="input mono" type="number" step="50000" min="0" name="credit_limit" id="rfCredit" value="${Math.round(Number(e.credit_limit || 0))}">
        </div>
        <div class="form-group">
          <label class="form-label">Skema Fee Biller &amp; Nilai</label>
          <div style="display:grid;grid-template-columns:115px 1fr;gap:6px;">
            <select class="input" name="biller_fee_type" id="rfFeeType">
              <option value="flat" ${(e.biller_fee_type || 'flat') === 'flat' ? 'selected' : ''}>Flat (Rp)</option>
              <option value="percent" ${e.biller_fee_type === 'percent' ? 'selected' : ''}>Persen (%)</option>
            </select>
            <input class="input mono" type="number" step="0.5" min="0" name="biller_fee_value" id="rfFeeVal" value="${e.biller_fee_value ?? 2500}">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Biaya Admin Loket di Struk Pelanggan (Rp)</label>
          <input class="input mono" type="number" step="500" min="0" name="biller_admin_charge" id="rfAdminCharge" value="${Math.round(Number(e.biller_admin_charge ?? 2500))}">
        </div>
        ${!isEdit ? `
          <div class="form-group">
            <label class="form-label">Saldo Deposit Awal (Rp)</label>
            <input class="input mono" type="number" step="50000" min="0" name="initial_balance" value="0">
          </div>
        ` : ''}
        <div class="form-group">
          <label class="form-label">${isEdit ? 'Reset PIN Login Portal (Kosongkan jika tetap)' : 'PIN Login Portal Mitra (4–8 Digit)'}</label>
          <input class="input mono" name="pin" maxlength="8" placeholder="${isEdit ? 'Kosongkan jika tidak diubah' : 'Default: 123456'}">
        </div>
        <div class="form-group">
          <label class="form-label">Rekening Bank Mitra</label>
          <input class="input" name="bank_info" value="${esc(e.bank_info || '')}" placeholder="BCA 1234567890 a.n ...">
        </div>
        <div class="form-group" style="grid-column:1/-1;">
          <label class="form-label">Alamat Outlet &amp; Catatan</label>
          <input class="input" name="address" value="${esc(e.address || '')}" placeholder="Alamat lengkap outlet / loket mitra">
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">${isEdit ? '💾 Simpan Perubahan' : '✓ Daftarkan Mitra'}</button>
      </div>
    </form>
  `, 720);

  const form = document.getElementById('resellerForm');
  form.querySelectorAll('[data-rtier]').forEach(btn => btn.addEventListener('click', () => {
    const t = btn.dataset.rtier;
    document.getElementById('rfTier').value = t;
    if (t === 'bronze') { document.getElementById('rfVDisc').value = 10; document.getElementById('rfFeeVal').value = 2000; document.getElementById('rfCredit').value = 0; }
    else if (t === 'silver') { document.getElementById('rfVDisc').value = 12; document.getElementById('rfFeeVal').value = 2500; document.getElementById('rfCredit').value = 250000; }
    else if (t === 'gold') { document.getElementById('rfVDisc').value = 15; document.getElementById('rfFeeVal').value = 2500; document.getElementById('rfCredit').value = 500000; }
    else if (t === 'platinum') { document.getElementById('rfVDisc').value = 18; document.getElementById('rfFeeVal').value = 3000; document.getElementById('rfCredit').value = 1000000; }
  }));

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('reseller_save', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) resellers(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openResellerModalById(id) {
  const a = _resellerCache.find(x => Number(x.id) === Number(id));
  if (a) openResellerModal(a);
}

function openResellerTopupModal(id) {
  const a = _resellerCache.find(x => Number(x.id) === Number(id));
  if (!a) return;
  openModal(`💳 Kelola Saldo Deposit — ${a.name}`, `
    <form id="rslTopupForm">
      <input type="hidden" name="reseller_id" value="${a.id}">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px;">
        <div style="padding:10px 12px;border-radius:10px;background:rgba(56,189,248,0.08);border:1px solid rgba(56,189,248,0.22);">
          <div style="font-size:10.5px;color:var(--text-muted);">Saldo Saat Ini</div>
          <div class="mono" style="font-weight:800;font-size:16px;color:${a.balance < 0 ? 'var(--rose)' : 'var(--emerald)'};">${fmtRp(a.balance)}</div>
        </div>
        <div style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.22);">
          <div style="font-size:10.5px;color:var(--text-muted);">Estimasi Saldo Baru</div>
          <div id="rslTopupNewBal" class="mono" style="font-weight:800;font-size:16px;color:var(--accent);">${fmtRp(a.balance + 500000)}</div>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Jenis Mutasi</label>
          <select class="input" name="tx_type" id="rtType">
            <option value="topup">💳 Top-up Deposit (+ Tambah Saldo)</option>
            <option value="settlement">💵 Setoran Pelunasan Kasbon (+ Kredit)</option>
            <option value="adjustment_credit">⚖ Koreksi Tambah Saldo (+ Kredit)</option>
            <option value="adjustment_debit">⚖ Koreksi Potong Saldo (- Debit)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Metode Pembayaran</label>
          <select class="input" name="payment_method">
            <option value="Transfer BCA">Transfer BCA</option>
            <option value="Transfer Mandiri">Transfer Mandiri</option>
            <option value="Transfer BRI">Transfer BRI</option>
            <option value="QRIS ISP">QRIS ISP</option>
            <option value="Tunai Kantor POP">Tunai Kantor POP</option>
          </select>
        </div>
        <div class="form-group" style="grid-column:1/-1;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;flex-wrap:wrap;gap:4px;">
            <label class="form-label" style="margin:0;">Nominal (Rp) *</label>
            <div style="display:flex;gap:4px;flex-wrap:wrap;">
              ${[100000, 250000, 500000, 1000000, 2000000, 5000000].map(n => `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 7px;font-size:10.5px;" data-rtamt="${n}">${(n / 1000).toLocaleString('id-ID')}rb</button>`).join('')}
            </div>
          </div>
          <input class="input mono" type="number" min="1000" step="1000" name="amount" id="rtAmt" value="500000" required>
        </div>
        <div class="form-group" style="grid-column:1/-1;">
          <label class="form-label">Catatan / Bukti Transfer</label>
          <input class="input" name="notes" placeholder="Contoh: Transfer masuk a.n ${esc(a.owner_name)}">
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">✓ Proses Mutasi Saldo</button>
      </div>
    </form>
  `, 560);

  const form = document.getElementById('rslTopupForm');
  const elType = document.getElementById('rtType');
  const elAmt = document.getElementById('rtAmt');
  const elNew = document.getElementById('rslTopupNewBal');
  const recalc = () => {
    const amt = Math.max(0, Number(elAmt.value || 0));
    const bal = elType.value === 'adjustment_debit' ? (Number(a.balance) - amt) : (Number(a.balance) + amt);
    elNew.textContent = fmtRp(bal);
    elNew.style.color = bal < 0 ? 'var(--rose)' : 'var(--emerald)';
  };
  elType.addEventListener('change', recalc);
  elAmt.addEventListener('input', recalc);
  form.querySelectorAll('[data-rtamt]').forEach(b => b.addEventListener('click', () => { elAmt.value = b.dataset.rtamt; recalc(); }));
  recalc();

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('reseller_topup', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) resellers(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function toggleResellerStatus(id, name, currentStatus) {
  const actionLbl = currentStatus === 'active' ? 'SUSPEND' : 'AKTIFKAN KEMBALI';
  if (!confirm(`Yakin ingin ${actionLbl} mitra ${name}?`)) return;
  try {
    const res = await api('reseller_toggle', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) resellers(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function reviewResellerTopup(id, decision, reqNo) {
  const msg = decision === 'approve'
    ? `Setujui top-up ${reqNo} dan langsung tambahkan ke saldo deposit mitra?`
    : `Tolak pengajuan top-up ${reqNo}?`;
  if (!confirm(msg)) return;
  try {
    const res = await api('reseller_topup_review', { method: 'POST', body: { id, decision } });
    toast(res.message, decision === 'approve' ? 'success' : 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) resellers(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function exportResellerLedgerCsv() {
  const rows = _resellerLedgerCache || [];
  if (!rows.length) { toast('Tidak ada data mutasi untuk diekspor.', 'warning'); return; }
  const headers = ['No Transaksi', 'Tanggal', 'Kode Mitra', 'Nama Mitra', 'Jenis', 'Arah', 'Referensi', 'Pelanggan', 'Bruto', 'Komisi', 'Net Mutasi', 'Saldo Awal', 'Saldo Akhir', 'Petugas', 'Catatan'];
  const csvCell = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
  const lines = [headers.map(csvCell).join(',')];
  rows.forEach(r => {
    lines.push([
      r.tx_no, r.created_at, r.reseller_code, r.reseller_name, r.tx_type, r.direction,
      r.reference_code, r.customer_name, r.gross_amount, r.commission_amount, r.net_amount,
      r.balance_before, r.balance_after, r.created_by, r.notes,
    ].map(csvCell).join(','));
  });
  const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `buku_besar_mitra_${new Date().toISOString().slice(0, 10)}.csv`;
  a.click();
  toast(`${rows.length} baris mutasi mitra diekspor ke CSV.`, 'success');
}


export const exportsMap = {
  resellers,
  switchResellerTab,
  applyResellerFilters,
  resetResellerFilters,
  applyResellerLedgerFilters,
  resetResellerLedgerFilters,
  jumpResellerBiller,
  jumpResellerVoucher,
  jumpResellerLedger,
  selectBillerAgent,
  searchBillerBills,
  pickBillerBill,
  dismissResellerReceipt,
  dismissResellerVoucherOrder,
  openResellerModal,
  openResellerModalById,
  openResellerTopupModal,
  toggleResellerStatus,
  reviewResellerTopup,
  exportResellerLedgerCsv,
};
