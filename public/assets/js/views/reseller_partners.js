/**
 * VizBill — Pendaftaran & Manajemen Mitra (Reseller Voucher, Reseller + Biller, & Loket Biller)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, state, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=11.44';

let _rpTab = 'all';
let _rpFilters = { tier: 'all', status: 'all', q: '' };
let _rpCache = { kpis: {}, agents: [], pops: [] };

function agentTypeBadge(type) {
  if (type === 'voucher') return '<span class="badge badge-info inv-tag-xs">🎫 Reseller Voucher</span>';
  if (type === 'biller') return '<span class="badge badge-warning inv-tag-xs">🧾 Loket Biller</span>';
  return '<span class="badge badge-purple inv-tag-xs">🏪 Reseller + Biller</span>';
}

function tierBadge(tier) {
  const t = String(tier || 'silver').toLowerCase();
  const map = {
    bronze:   ['🥉 Bronze', 'badge-muted'],
    silver:   ['🥈 Silver', 'badge-info'],
    gold:     ['🏆 Gold', 'badge-warning'],
    platinum: ['💎 Platinum', 'badge-purple'],
  };
  const [lbl, cls] = map[t] || [t.toUpperCase(), 'badge-muted'];
  return `<span class="badge ${cls} inv-tag-xs">${lbl}</span>`;
}

export async function reseller_partners(el, forcedTab = null) {
  if (forcedTab) _rpTab = forcedTab;
  const res = await api('reseller_partners', {
    params: {
      type: _rpTab === 'all' ? 'all' : _rpTab,
      tier: _rpFilters.tier,
      status: _rpFilters.status,
      q: _rpFilters.q,
    },
  });
  const d = res.data || {};
  _rpCache = d;
  const k = d.kpis || {};
  const agents = d.agents || [];

  const sbTopup = document.getElementById('badgeTopupPending');
  if (sbTopup) {
    const pCnt = Number(k.pending_topups || 0);
    sbTopup.textContent = pCnt;
    sbTopup.style.display = pCnt > 0 ? 'inline-flex' : 'none';
  }

  const activeFilterCnt = [_rpFilters.q, _rpFilters.tier !== 'all', _rpFilters.status !== 'all'].filter(Boolean).length;
  const filterOpen = isFinFilterOpen('rp');

  el.innerHTML = `
    <div class="fin-page">
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="fin-tab-pills">
            <button type="button" class="fin-tab-pill ${_rpTab === 'all' ? 'active' : ''}" onclick="Views.switchPartnerTab('all')">
              <span>Semua Mitra</span><span class="fin-tab-cnt">${Number(k.total_agents || 0)}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_rpTab === 'voucher' ? 'active' : ''}" onclick="Views.switchPartnerTab('voucher')">
              <span>Reseller Voucher</span><span class="fin-tab-cnt">${Number(k.voucher_only || 0)}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_rpTab === 'both' ? 'active' : ''}" onclick="Views.switchPartnerTab('both')">
              <span>Reseller + Biller</span><span class="fin-tab-cnt">${Number(k.both_agents || 0)}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_rpTab === 'biller' ? 'active' : ''}" onclick="Views.switchPartnerTab('biller')">
              <span>Biller</span><span class="fin-tab-cnt">${Number(k.biller_only || 0)}</span>
            </button>
          </div>
          <div class="fin-cmd-actions">
            ${renderFinFilterToggle('rp', 'rpFilterPanel', 'rpFilterToggleBtn', 'rpQuickResetBtn', activeFilterCnt, 'Views.resetPartnerFilters()')}
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openPartnerModal(null, 'voucher')">+ Reseller Voucher</button>
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openPartnerModal(null, 'both')">+ Reseller + Biller</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openPartnerModal(null, 'biller')">+ Biller</button>
          </div>
        </div>

        <div id="rpFilterPanel" class="fin-filter-panel ${filterOpen ? '' : 'is-hidden'}">
          <div class="fin-filter-grid">
            <div>
              <label class="fin-filter-lbl">Cari Mitra / Kode / Pemilik / HP</label>
              <input id="rpQueryInp" class="input" placeholder="🔍 Nama outlet, AGN-..., 0812..." value="${esc(_rpFilters.q)}" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyPartnerFilters();}">
            </div>
            <div>
              <label class="fin-filter-lbl">Tier Kemitraan</label>
              <select id="rpTierSel" class="input" onchange="Views.applyPartnerFilters()">
                <option value="all" ${_rpFilters.tier === 'all' ? 'selected' : ''}>Semua Tier</option>
                <option value="bronze" ${_rpFilters.tier === 'bronze' ? 'selected' : ''}>🥉 Bronze</option>
                <option value="silver" ${_rpFilters.tier === 'silver' ? 'selected' : ''}>🥈 Silver</option>
                <option value="gold" ${_rpFilters.tier === 'gold' ? 'selected' : ''}>🏆 Gold</option>
                <option value="platinum" ${_rpFilters.tier === 'platinum' ? 'selected' : ''}>💎 Platinum</option>
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Status Akun</label>
              <select id="rpStatusSel" class="input" onchange="Views.applyPartnerFilters()">
                <option value="all" ${_rpFilters.status === 'all' ? 'selected' : ''}>Semua Status</option>
                <option value="active" ${_rpFilters.status === 'active' ? 'selected' : ''}>✓ Aktif</option>
                <option value="suspended" ${_rpFilters.status === 'suspended' ? 'selected' : ''}>⛔ Suspended</option>
              </select>
            </div>
          </div>
          <div style="display:flex;justify-content:flex-end;gap:6px;">
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyPartnerFilters()">Terapkan</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetPartnerFilters()">↺ Reset</button>
          </div>
        </div>
      </div>

      ${renderFinKpis([
        {
          key: 'all', tone: 'fin-tone-slate',
          title: 'Total Mitra Terdaftar', value: String(Number(k.total_agents || 0)),
          pill: `${Number(k.active_agents || 0)} aktif`,
          meta: `${Number(k.voucher_only || 0)} Voucher • ${Number(k.both_agents || 0)} Rsl+Biller • ${Number(k.biller_only || 0)} Biller`,
          onclick: "Views.switchPartnerTab('all')",
        },
        {
          key: 'voucher', tone: 'fin-tone-emerald',
          title: 'Agen Penjual Voucher', value: String(Number(k.voucher_only || 0) + Number(k.both_agents || 0)),
          pill: 'Hotspot POS', valStyle: 'color:var(--emerald);',
          meta: `${Number(k.voucher_only || 0)} khusus Voucher • ${Number(k.both_agents || 0)} gabungan`,
          onclick: "Views.switchPartnerTab('voucher')",
        },
        {
          key: 'biller', tone: 'fin-tone-amber',
          title: 'Loket Biller Tagihan', value: String(Number(k.biller_only || 0) + Number(k.both_agents || 0)),
          pill: 'Loket PPOB',
          meta: `${Number(k.biller_only || 0)} khusus Biller • Kelola tarif di Master Biller`,
          onclick: "App.navigate('biller_master')",
        },
        {
          key: 'topup', tone: 'fin-tone-violet',
          title: 'Total Saldo Deposit Mitra', value: fmtRp(k.total_deposit || 0),
          pill: 'Deposit Aktif',
          meta: `Limit Kasbon: ${fmtRp(k.total_credit_limit || 0)} • Pending Top-Up: ${Number(k.pending_topups || 0)}`,
          onclick: "App.navigate('reseller_topups')",
        },
      ], _rpTab, 4)}

      <div class="card" style="padding:14px 16px;">
        <div class="table-wrap">
          <table class="data-table gcb-table">
            <thead>
              <tr>
                <th>Kode &amp; Mitra</th>
                <th>Tipe &amp; Tier</th>
                <th>Pemilik, Area &amp; POP</th>
                <th>Saldo &amp; Limit</th>
                <th>Skema Komisi / Fee</th>
                <th>Status</th>
                <th class="text-right">Aksi</th>
              </tr>
            </thead>
            <tbody>
              ${agents.length ? agents.map(a => `
                <tr>
                  <td>
                    <div class="mono" style="font-weight:800;color:var(--accent);">${esc(a.code)}</div>
                    <div style="font-weight:700;font-size:12.5px;">${esc(a.name)}</div>
                  </td>
                  <td>
                    <div style="display:flex;gap:4px;flex-wrap:wrap;">${agentTypeBadge(a.agent_type)} ${tierBadge(a.tier)}</div>
                  </td>
                  <td>
                    <div style="font-weight:600;font-size:12px;">${esc(a.owner_name)}</div>
                    <div class="text-muted mono" style="font-size:10.5px;">📱 ${esc(a.phone)} • ${esc(a.area || '-')} (${esc(a.pop_code || 'PUSAT')})</div>
                  </td>
                  <td>
                    <div class="mono" style="font-weight:800;color:${a.balance < 0 ? 'var(--rose)' : 'var(--emerald)'};">${fmtRp(a.balance)}</div>
                    <div class="text-muted mono" style="font-size:10.5px;">Limit: ${fmtRp(a.credit_limit)}</div>
                  </td>
                  <td style="font-size:11.5px;">
                    ${a.agent_type !== 'biller' ? `<div>🎫 Diskon Vcr: <b class="mono">${a.voucher_discount_pct}%</b></div>` : ''}
                    ${a.agent_type !== 'voucher' ? `<div class="text-muted">🧾 Fee Biller: <b class="mono">${a.biller_fee_type === 'percent' ? `${a.biller_fee_value}%` : fmtRp(a.biller_fee_value)}</b> • Adm ${fmtRp(a.biller_admin_charge)}</div>` : ''}
                  </td>
                  <td>
                    <span class="badge ${a.status === 'active' ? 'badge-success' : 'badge-danger'} inv-tag-xs">${a.status === 'active' ? '✓ AKTIF' : '⛔ SUSPEND'}</span>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <div style="display:inline-flex;gap:4px;flex-wrap:nowrap;">
                      <button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.openPartnerTopupModalById(${a.id})" title="Isi Saldo / Penyesuaian">💳 Isi Saldo</button>
                      <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openPartnerModalById(${a.id})" title="Edit Profil Mitra">✎ Edit</button>
                      <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:${a.status === 'active' ? 'var(--rose)' : 'var(--emerald)'};" onclick="Views.togglePartnerStatus(${a.id}, '${escJs(a.name)}', '${escJs(a.status)}')" title="${a.status === 'active' ? 'Suspend Mitra' : 'Aktifkan Kembali'}">${a.status === 'active' ? '⏸' : '▶'}</button>
                    </div>
                  </td>
                </tr>
              `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:32px;">Belum ada mitra pada kategori &amp; filter ini. Klik tombol pendaftaran di atas.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}

function switchPartnerTab(tab) {
  _rpTab = tab;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_partners(vc);
}

function applyPartnerFilters() {
  _rpFilters = {
    q: (document.getElementById('rpQueryInp')?.value || '').trim(),
    tier: document.getElementById('rpTierSel')?.value || 'all',
    status: document.getElementById('rpStatusSel')?.value || 'all',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_partners(vc);
}

function resetPartnerFilters() {
  _rpFilters = { tier: 'all', status: 'all', q: '' };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_partners(vc);
}

async function openPartnerModal(existing = null, presetAgentType = null, onSaved = null) {
  if (!state.cache.pops || !state.cache.pops.length) {
    try { const pp = await api('pops'); state.cache.pops = pp.data || []; } catch (_) {}
  }
  const pops = state.cache.pops || _rpCache.pops || [];
  const e = existing || {};
  const isEdit = !!e.id;
  const initType = e.agent_type || presetAgentType || 'voucher';
  const typeTitle = initType === 'voucher' ? 'Reseller Voucher' : (initType === 'biller' ? 'Loket Biller' : 'Reseller + Biller');

  openModal(isEdit ? `✎ Edit Mitra — ${esc(e.code)}` : `🏪 Pendaftaran Mitra ${typeTitle}`, `
    <form id="partnerRegForm">
      ${isEdit ? `<input type="hidden" name="id" value="${e.id}">` : ''}

      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding:8px 12px;border-radius:10px;background:rgba(30,75,122,0.06);border:1px solid rgba(30,75,122,0.2);margin-bottom:12px;">
        <span style="font-size:11px;font-weight:800;color:var(--accent);">✦ PRESET TIER:</span>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rtier="bronze">🥉 Bronze (10% • Fee 2rb)</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rtier="silver">🥈 Silver (12% • Fee 2.5rb)</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rtier="gold">🏆 Gold (15% • Fee 2.5rb • Limit 500rb)</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rtier="platinum">💎 Platinum (18% • Fee 3rb • Limit 1jt)</button>
      </div>

      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Jenis Kemitraan *</label>
          <select class="input" name="agent_type" id="rfAgentType">
            <option value="voucher" ${initType === 'voucher' ? 'selected' : ''}>🎫 Reseller Voucher (Khusus Penjualan Voucher Hotspot)</option>
            <option value="both" ${initType === 'both' ? 'selected' : ''}>🏪 Reseller + Biller (Penjualan Voucher &amp; Loket Pembayaran Tagihan)</option>
            <option value="biller" ${initType === 'biller' ? 'selected' : ''}>🧾 Loket Biller (Khusus Pembayaran Tagihan Pelanggan ISP)</option>
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">Nama Outlet / Mitra *</label>
          <input class="input" name="name" value="${esc(e.name || '')}" placeholder="Contoh: Warung Kopi Barokah" required>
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
            ${pops.length ? pops.map(p => `<option value="${p.id}" ${Number(e.pop_id || 0) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.name)}</option>`).join('') : '<option value="1">POP Pusat</option>'}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Area / Cluster</label>
          <input class="input" name="area" value="${esc(e.area || '')}" placeholder="Contoh: Kemang / Dago">
        </div>
        <div class="form-group">
          <label class="form-label">Limit Kasbon / Piutang (Rp)</label>
          <input class="input mono" type="number" step="50000" min="0" name="credit_limit" id="rfCredit" value="${Math.round(Number(e.credit_limit || 0))}">
        </div>

        <div class="form-group" id="rfVoucherWrap">
          <label class="form-label">Diskon / Komisi Voucher (%)</label>
          <input class="input mono" type="number" step="0.5" min="0" max="60" name="voucher_discount_pct" id="rfVDisc" value="${e.voucher_discount_pct ?? 15}">
        </div>
        <div class="form-group" id="rfBillerFeeWrap">
          <label class="form-label">Skema Fee Biller &amp; Nilai</label>
          <div style="display:grid;grid-template-columns:110px 1fr;gap:6px;">
            <select class="input" name="biller_fee_type" id="rfFeeType">
              <option value="flat" ${(e.biller_fee_type || 'flat') === 'flat' ? 'selected' : ''}>Flat (Rp)</option>
              <option value="percent" ${e.biller_fee_type === 'percent' ? 'selected' : ''}>Persen (%)</option>
            </select>
            <input class="input mono" type="number" step="0.5" min="0" name="biller_fee_value" id="rfFeeVal" value="${e.biller_fee_value ?? 2500}">
          </div>
        </div>
        <div class="form-group" id="rfBillerAdminWrap">
          <label class="form-label">Biaya Admin Loket di Struk (Rp)</label>
          <input class="input mono" type="number" step="500" min="0" name="biller_admin_charge" id="rfAdminCharge" value="${Math.round(Number(e.biller_admin_charge ?? 2500))}">
        </div>

        ${!isEdit ? `
          <div class="form-group">
            <label class="form-label">Saldo Deposit Awal (Rp)</label>
            <input class="input mono" type="number" step="50000" min="0" name="initial_balance" value="0">
          </div>
        ` : ''}
        <div class="form-group">
          <label class="form-label">${isEdit ? 'Reset PIN Portal (Kosong = Tetap)' : 'PIN Portal Mitra (4–8 Digit)'}</label>
          <input class="input mono" name="pin" maxlength="8" placeholder="${isEdit ? 'Kosongkan jika tetap' : 'Default: 123456'}">
        </div>
        <div class="form-group">
          <label class="form-label">Rekening Bank Mitra</label>
          <input class="input" name="bank_info" value="${esc(e.bank_info || '')}" placeholder="BCA 1234567890 a.n ...">
        </div>
        <div class="form-group full">
          <label class="form-label">Alamat Outlet &amp; Catatan</label>
          <input class="input" name="address" value="${esc(e.address || '')}" placeholder="Alamat lengkap outlet / loket mitra">
        </div>
      </div>

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">${isEdit ? '💾 Simpan Perubahan' : '✓ Daftarkan Mitra'}</button>
      </div>
    </form>
  `, 700);

  const form = document.getElementById('partnerRegForm');
  const selType = document.getElementById('rfAgentType');
  const vWrap = document.getElementById('rfVoucherWrap');
  const bFeeWrap = document.getElementById('rfBillerFeeWrap');
  const bAdmWrap = document.getElementById('rfBillerAdminWrap');
  const syncTypeFields = () => {
    const t = selType?.value || 'both';
    if (vWrap) vWrap.style.display = t === 'biller' ? 'none' : '';
    if (bFeeWrap) bFeeWrap.style.display = t === 'voucher' ? 'none' : '';
    if (bAdmWrap) bAdmWrap.style.display = t === 'voucher' ? 'none' : '';
  };
  selType?.addEventListener('change', syncTypeFields);
  syncTypeFields();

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
      if (typeof onSaved === 'function') {
        onSaved(res.data);
      } else {
        const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
        if (vc && typeof Views[state.route] === 'function') Views[state.route](vc);
      }
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openPartnerModalById(id) {
  const a = (_rpCache.agents || []).find(x => Number(x.id) === Number(id));
  if (a) openPartnerModal(a);
}

function openPartnerTopupModalById(id, afterCallback = null) {
  const a = (_rpCache.agents || []).find(x => Number(x.id) === Number(id));
  if (a) openPartnerTopupModal(a, afterCallback);
}

function openPartnerTopupModal(agent, afterCallback = null) {
  if (!agent) return;
  const defaultDue = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  const defaultPic = window.App?.state?.user?.full_name || 'Admin';
  openModal(`💳 Isi Saldo Deposit — ${esc(agent.name)}`, `
    <form id="rpTopupForm">
      <input type="hidden" name="reseller_id" value="${agent.id}">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px;">
        <div style="padding:10px 12px;border-radius:10px;background:rgba(30,75,122,0.06);border:1px solid rgba(30,75,122,0.2);">
          <div style="font-size:10.5px;color:var(--text-muted);">Saldo Saat Ini</div>
          <div class="mono" style="font-weight:800;font-size:16px;white-space:nowrap;color:${agent.balance < 0 ? 'var(--rose)' : 'var(--emerald)'};">${fmtRp(agent.balance)}</div>
        </div>
        <div style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.24);">
          <div style="font-size:10.5px;color:var(--text-muted);">Estimasi Saldo Baru</div>
          <div id="rpTopupNewBal" class="mono" style="font-weight:800;font-size:16px;white-space:nowrap;color:var(--accent);">${fmtRp(agent.balance + 500000)}</div>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Jenis Mutasi *</label>
          <select class="input" name="tx_type" id="rpTopupType">
            <option value="topup">💳 Top-Up Deposit Tunai / Transfer (+ Tambah Saldo &amp; Masuk Kas)</option>
            <option value="topup_kasbon">⏳ Isi Saldo Kasbon / Tempo (Masuk Penagihan Reseller)</option>
            <option value="settlement">💵 Koreksi Setoran Saldo (+ Kredit)</option>
            <option value="adjustment_credit">⚖ Koreksi Tambah Saldo (+ Kredit)</option>
            <option value="adjustment_debit">⚖ Koreksi Potong Saldo (- Debit)</option>
          </select>
        </div>
        <div class="form-group" id="rpPayMethodWrap">
          <label class="form-label">Metode Pembayaran</label>
          <select id="rpPayMethodSel" class="input" name="payment_method">
            <option value="Cash / Tunai">💵 Cash / Tunai</option>
            <option value="Transfer">🏦 Transfer</option>
            <option value="Kasbon / Tempo" hidden>⏳ Kasbon / Tempo (Bayar Nanti)</option>
          </select>
        </div>
        <div class="form-group" id="rpDueDateWrap">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;gap:6px;">
            <label class="form-label" style="margin:0;">Tanggal Jatuh Tempo</label>
            <button type="button" id="rpUseKasbonBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="font-size:10px;padding:1px 6px;color:#b45309;border-color:rgba(217,119,6,0.35);">⏳ Pakai Kasbon</button>
          </div>
          <input id="rpDueDateInp" type="date" class="input mono" name="due_date" value="${esc(defaultDue)}" disabled>
        </div>
        <div class="form-group" id="rpCollectorWrap" style="display:none;">
          <label class="form-label">Nama Penagih / PIC <span class="text-muted" style="font-size:10px;font-weight:600;">🔒 Sesuai Akun</span></label>
          <input class="input" name="collector_name" value="${esc(defaultPic)}" readonly style="background:var(--bg-elevated);color:var(--text-secondary);cursor:not-allowed;" title="Terkunci sesuai akun login">
        </div>
        <div class="form-group" id="rpAreaWrap" style="display:none;">
          <label class="form-label">Wilayah / Area Penagihan</label>
          <input class="input" name="area" value="${esc(agent.area || '')}" placeholder="Wilayah / area mitra">
        </div>
        <div class="form-group full">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;flex-wrap:wrap;gap:4px;">
            <label class="form-label" style="margin:0;">Nominal (Rp) *</label>
            <div style="display:flex;gap:4px;flex-wrap:wrap;">
              ${[100000, 250000, 500000, 1000000, 2000000, 5000000].map(n => `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rpamt="${n}">${(n / 1000).toLocaleString('id-ID')}rb</button>`).join('')}
            </div>
          </div>
          <input class="input mono" type="number" min="1000" step="1000" name="amount" id="rpTopupAmt" value="500000" required>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan / Bukti Transfer</label>
          <input id="rpNotesInp" class="input" name="notes" placeholder="Contoh: Transfer masuk a.n ${esc(agent.owner_name || '')}">
        </div>
        <div id="rpKasbonHint" class="form-group full" style="display:none;padding:9px 12px;border-radius:10px;background:rgba(217,119,6,0.08);border:1px solid rgba(217,119,6,0.28);font-size:11.5px;color:#92400e;line-height:1.45;margin-bottom:0;">
          <b>⏳ Mode Penagihan Kasbon:</b> Saldo deposit mitra langsung bertambah saat ini, dan tagihan piutang otomatis masuk ke <b>Penagihan Reseller</b> sesuai <b>Tanggal Jatuh Tempo</b> &amp; <b>PIC</b>. Dana masuk ke <b>Buku Kas Global</b> setelah dibayar &amp; divalidasi di <b>Pelunasan Reseller</b>.
        </div>
      </div>

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="rpSubmitBtn" type="submit" class="btn btn-emerald">✓ Proses Isi Saldo</button>
      </div>
    </form>
  `, 580);

  const form = document.getElementById('rpTopupForm');
  const elType = document.getElementById('rpTopupType');
  const paySel = document.getElementById('rpPayMethodSel');
  const dueInp = document.getElementById('rpDueDateInp');
  const useKasBtn = document.getElementById('rpUseKasbonBtn');
  const colWrap = document.getElementById('rpCollectorWrap');
  const areaWrap = document.getElementById('rpAreaWrap');
  const elAmt = document.getElementById('rpTopupAmt');
  const elNew = document.getElementById('rpTopupNewBal');
  const elNotes = document.getElementById('rpNotesInp');
  const kasHint = document.getElementById('rpKasbonHint');
  const submitBtn = document.getElementById('rpSubmitBtn');

  useKasBtn?.addEventListener('click', () => {
    if (elType) {
      elType.value = elType.value === 'topup_kasbon' ? 'topup' : 'topup_kasbon';
      recalc();
      if (elType.value === 'topup_kasbon') dueInp?.focus();
    }
  });

  const recalc = () => {
    const isKasbon = elType?.value === 'topup_kasbon';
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
    if (elNotes) {
      elNotes.placeholder = isKasbon
        ? 'Contoh: Isi saldo kasbon tempo 2 hari'
        : `Contoh: Transfer masuk a.n ${agent.owner_name || ''}`;
    }
    if (submitBtn) {
      submitBtn.textContent = isKasbon ? '⏳ Proses Isi Saldo Kasbon' : '✓ Proses Isi Saldo';
    }
    const amt = Math.max(0, Number(elAmt.value || 0));
    const bal = elType.value === 'adjustment_debit' ? (Number(agent.balance) - amt) : (Number(agent.balance) + amt);
    elNew.textContent = fmtRp(bal);
    elNew.style.color = bal < 0 ? 'var(--rose)' : 'var(--emerald)';
  };
  elType?.addEventListener('change', recalc);
  elAmt?.addEventListener('input', recalc);
  form.querySelectorAll('[data-rpamt]').forEach(b => b.addEventListener('click', () => { elAmt.value = b.dataset.rpamt; recalc(); }));
  recalc();

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('reseller_topup', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      window.App?.refreshNavBadges?.();
      if (typeof afterCallback === 'function') {
        afterCallback();
      } else {
        const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
        if (vc && typeof Views[state.route] === 'function') Views[state.route](vc);
      }
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function togglePartnerStatus(id, name, currentStatus) {
  const lbl = currentStatus === 'active' ? 'SUSPEND' : 'AKTIFKAN KEMBALI';
  if (!confirm(`Yakin ingin ${lbl} mitra ${name}?`)) return;
  try {
    const res = await api('reseller_toggle', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc && typeof Views[state.route] === 'function') Views[state.route](vc);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  reseller_partners,
  switchPartnerTab,
  applyPartnerFilters,
  resetPartnerFilters,
  openPartnerModal,
  openPartnerModalById,
  openPartnerTopupModal,
  openPartnerTopupModalById,
  togglePartnerStatus,
};
