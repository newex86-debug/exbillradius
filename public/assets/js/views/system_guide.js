/**
 * VizBill — Panduan Lengkap Alur Sistem & Auto-Update Dokumentasi
 */
import { api, esc, escJs, toast } from './shared.js?v=12.02';

let _sgCat = 'all'; // 'all' | 'Voucher & Reseller' | 'Kas Kantor' | 'Tagihan Pelanggan' | 'Biller PPOB' | 'Audit & Sinkron' | 'changelog'
let _sgQuery = '';
let _sgCache = null;
let _sgHostEl = null;

function renderStepCard(step) {
  return `
    <div style="display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border-radius:10px;border:1px solid var(--border);background:var(--bg-elevated);">
      <span style="width:24px;height:24px;border-radius:50%;background:#0f172a;color:#fff;font-size:11px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">${Number(step.no || 1)}</span>
      <div style="flex:1;min-width:0;">
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:3px;">
          <b style="font-size:12.5px;color:var(--text-primary);">${esc(step.title)}</b>
          ${step.actor ? `<span class="badge badge-info inv-tag-xs">${esc(step.actor)}</span>` : ''}
          ${step.menu ? `<span class="badge badge-muted inv-tag-xs mono">${esc(step.menu)}</span>` : ''}
        </div>
        <div style="font-size:12px;color:var(--text-secondary);line-height:1.5;">${esc(step.desc)}</div>
      </div>
    </div>
  `;
}

function renderSectionCard(sec) {
  const rules = sec.mapping_rules || [];
  const notes = sec.audit_notes || [];
  return `
    <div class="card" style="padding:14px 16px;margin-bottom:12px;">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
        <div>
          <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;">
            <span style="font-size:16px;">${esc(sec.icon || '📘')}</span>
            <h3 class="card-title" style="margin:0;">${esc(sec.title)}</h3>
            <span class="badge badge-muted inv-tag-xs">${esc(sec.category)}</span>
            ${sec.updated_badge ? `<span class="badge badge-success inv-tag-xs">AUTO-SYNC ${esc(sec.updated_badge)}</span>` : ''}
          </div>
          <div class="card-subtitle" style="margin-top:4px;">${esc(sec.summary)}</div>
        </div>
      </div>

      <div style="display:flex;flex-direction:column;gap:8px;">
        ${(sec.steps || []).map(renderStepCard).join('')}
      </div>

      ${rules.length ? `
      <div style="margin-top:12px;">
        <div style="font-size:11px;font-weight:800;text-transform:uppercase;color:#475569;margin-bottom:6px;letter-spacing:0.03em;">Matriks Efek Saldo, Penagihan &amp; Buku Kas</div>
        <div class="table-wrap" style="border:1px solid var(--border);border-radius:10px;">
          <table class="data-table gcb-table" style="margin:0;">
            <thead>
              <tr>
                <th>SKENARIO / SKEMA</th>
                <th>SALDO MITRA / DOMPET</th>
                <th>PENAGIHAN / STATUS</th>
                <th>EFEK KE KEUANGAN / BUKU KAS</th>
              </tr>
            </thead>
            <tbody>
              ${rules.map(r => `
                <tr>
                  <td><b style="font-size:12px;">${esc(r.skema)}</b></td>
                  <td style="font-size:11.5px;">${esc(r.saldo_mitra)}</td>
                  <td style="font-size:11.5px;">${esc(r.penagihan)}</td>
                  <td style="font-size:11.5px;font-weight:600;color:#059669;">${esc(r.keuangan_kas)}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>` : ''}

      ${notes.length ? `
      <div style="margin-top:10px;padding:9px 12px;border-radius:9px;background:rgba(37,99,235,0.05);border:1px solid rgba(37,99,235,0.2);">
        <div style="font-size:10.5px;font-weight:800;color:#1d4ed8;text-transform:uppercase;margin-bottom:4px;">Catatan Audit &amp; Kontrol Otomatis</div>
        <ul style="margin:0;padding-left:16px;font-size:11.5px;color:var(--text-secondary);line-height:1.5;">
          ${notes.map(n => `<li>${esc(n)}</li>`).join('')}
        </ul>
      </div>` : ''}
    </div>
  `;
}

function renderSystemGuideBody() {
  const host = _sgHostEl || document.getElementById('vfGuideHost') || document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (!host || !_sgCache) return;
  const d = _sgCache;
  const meta = d.meta || {};
  const cfg = d.live_config || {};
  const allSecs = d.sections || [];
  const allLogs = d.changelog || [];
  const cats = ['all', ...Array.from(new Set(allSecs.map(s => s.category))), 'changelog'];

  const qLow = _sgQuery.trim().toLowerCase();
  const filteredSecs = allSecs.filter(s => {
    if (_sgCat === 'changelog') return false;
    if (_sgCat !== 'all' && s.category !== _sgCat) return false;
    if (!qLow) return true;
    const hay = [
      s.title, s.category, s.summary,
      ...(s.steps || []).map(st => `${st.title} ${st.actor} ${st.menu} ${st.desc}`),
      ...(s.mapping_rules || []).map(mr => `${mr.skema} ${mr.saldo_mitra} ${mr.penagihan} ${mr.keuangan_kas}`),
      ...(s.audit_notes || []),
    ].join(' ').toLowerCase();
    return hay.includes(qLow);
  });

  const filteredLogs = allLogs.filter(c => {
    if (_sgCat !== 'all' && _sgCat !== 'changelog') return false;
    if (!qLow) return true;
    const hay = `${c.hash} ${c.version} ${c.date} ${c.title} ${(c.changed_files || []).join(' ')}`.toLowerCase();
    return hay.includes(qLow);
  });

  host.innerHTML = `
    <div class="fin-page">
      <div class="ex-kpi-row ex-kpi-4" style="margin-bottom:12px;">
        <div class="ex-kpi-card" style="--ex-accent:#4f46e5;">
          <div>
            <div class="ex-kpi-lbl">VERSI &amp; AUTO-SYNC</div>
            <div class="ex-kpi-val mono" style="color:#4f46e5;">v${esc(meta.app_version || '11.62')}</div>
            <div class="ex-kpi-sub mono">Sync: ${esc(String(meta.generated_at || '-').slice(0, 16))}</div>
          </div>
          <div class="ex-kpi-ico">📘</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#10b981;">
          <div>
            <div class="ex-kpi-lbl">SIKLUS &amp; ATURAN AKTIF</div>
            <div class="ex-kpi-val" style="font-size:15px;color:var(--emerald);">${esc(cfg.payment_mode || 'Prabayar')}</div>
            <div class="ex-kpi-sub">${esc(cfg.cycle_label || '-')} • Prorata: <b>${cfg.prorata_enabled ? 'ON' : 'OFF'}</b></div>
          </div>
          <div class="ex-kpi-ico">🗓️</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#2563eb;">
          <div>
            <div class="ex-kpi-lbl">AKUN KAS &amp; MITRA AKTIF</div>
            <div class="ex-kpi-val" style="color:#2563eb;">${Number((cfg.accounts || []).length)} <span style="font-size:12px;font-weight:700;">Kas/Bank</span></div>
            <div class="ex-kpi-sub">${Number(cfg.active_resellers || 0)} Mitra • ${Number(cfg.hotspot_packages || 0)} Profil Hotspot</div>
          </div>
          <div class="ex-kpi-ico">🏦</div>
        </div>
        <div class="ex-kpi-card ex-kpi-dark">
          <div>
            <div class="ex-kpi-lbl">FINGERPRINT KODE LIVE</div>
            <div class="ex-kpi-val mono" style="font-size:15px;">#${esc(meta.fingerprint || '-')}</div>
            <div class="ex-kpi-sub" style="color:#94a3b8;">${Number(meta.route_count || 0)} Route • ${Number(meta.service_count || 0)} Service</div>
          </div>
          <div class="ex-kpi-ico">⚡</div>
        </div>
      </div>

      <div class="card" style="padding:12px 14px;margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
          <div class="ex-card-tabs">
            ${cats.map(c => {
              const lbl = c === 'all' ? 'Semua Panduan' : (c === 'changelog' ? `Riwayat Update Auto (${allLogs.length})` : c);
              return `<button type="button" class="ex-card-tab-btn ${_sgCat === c ? 'is-active' : ''}" onclick="Views.setSystemGuideCategory('${escJs(c)}')">${esc(lbl)}</button>`;
            }).join('')}
          </div>
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <input id="sgSearchInp" class="input" style="max-width:250px;padding:6px 10px;font-size:12px;" value="${esc(_sgQuery)}" placeholder="🔍 Cari alur, menu, status..." oninput="Views.setSystemGuideQuery(this.value)">
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.refreshSystemGuideNow()">🔄 Sinkron Auto</button>
            <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.printSystemGuide()">🖨 Print</button>
          </div>
        </div>
        <div style="font-size:11.5px;color:var(--text-secondary);">
          ℹ️ Panduan ini membaca langsung konfigurasi billing aktif <b>${esc(meta.isp_name || 'VizBill')}</b> (Terbit tgl <b>${Number(cfg.issue_day || 1)}</b>, JT tgl <b>${Number(cfg.due_day || 12)}</b>, Isolir jam <b>${esc(cfg.isolir_time || '23:59')} WIB</b>, PPN <b>${Number(cfg.ppn_rate || 11)}%</b>) serta <i>manifest</i> commit terbaru sehingga isi panduan &amp; riwayat perbaikan ikut terbarui otomatis setiap kali aplikasi diupdate.
        </div>
      </div>

      ${filteredSecs.map(renderSectionCard).join('')}

      ${filteredLogs.length ? `
      <div class="card" style="padding:14px 16px;">
        <div class="card-header" style="margin-bottom:10px;">
          <div>
            <h3 class="card-title" style="margin:0;">📜 Riwayat Update &amp; Perbaikan Otomatis</h3>
            <div class="card-subtitle">Diambil otomatis dari manifest update build &amp; riwayat commit terbaru (${esc(meta.latest_mtime || '-')})</div>
          </div>
        </div>
        <div class="table-wrap">
          <table class="data-table gcb-table">
            <thead>
              <tr>
                <th>VERSI / HASH</th>
                <th>TANGGAL</th>
                <th>RINGKASAN PERUBAHAN &amp; PERBAIKAN</th>
                <th>MODUL TERDAMPAK</th>
              </tr>
            </thead>
            <tbody>
              ${filteredLogs.map(lg => `
                <tr>
                  <td style="white-space:nowrap;">
                    ${lg.version ? `<span class="badge badge-success inv-tag-xs">${esc(lg.version)}</span> ` : ''}
                    <span class="mono text-muted" style="font-size:11px;">${esc(lg.hash || '-')}</span>
                  </td>
                  <td class="mono text-muted" style="white-space:nowrap;font-size:11.5px;">${esc(lg.date || '-')}</td>
                  <td>
                    <div style="font-weight:700;font-size:12.5px;">${esc(lg.title || '-')}</div>
                    ${(lg.changed_files || []).length ? `<div class="mono text-muted" style="font-size:10.5px;margin-top:2px;">${esc((lg.changed_files || []).slice(0, 4).join(' • '))}</div>` : ''}
                  </td>
                  <td style="white-space:nowrap;">
                    ${(lg.modules || []).map(m => `<span class="badge badge-info inv-tag-xs" style="margin-right:3px;">${esc(m)}</span>`).join('')}
                  </td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>` : ''}

      ${(!filteredSecs.length && !filteredLogs.length) ? '<div class="card text-center text-muted" style="padding:36px;">Tidak ada topik panduan yang cocok dengan pencarian Anda.</div>' : ''}
    </div>
  `;
}

export async function system_guide(el, forceRefresh = false) {
  if (el) _sgHostEl = el;
  const res = await api('system_guide', { params: forceRefresh ? { refresh: '1' } : {} });
  _sgCache = res.data || {};
  renderSystemGuideBody();
}

function setSystemGuideCategory(cat) {
  _sgCat = cat || 'all';
  renderSystemGuideBody();
}

function setSystemGuideQuery(q) {
  const inpBefore = document.getElementById('sgSearchInp');
  const selPos = (inpBefore && typeof inpBefore.selectionStart === 'number') ? inpBefore.selectionStart : null;
  _sgQuery = q || '';
  renderSystemGuideBody();
  const inpAfter = document.getElementById('sgSearchInp');
  if (inpAfter && typeof inpAfter.focus === 'function') {
    inpAfter.focus();
    const pos = selPos !== null ? selPos : _sgQuery.length;
    if (typeof inpAfter.setSelectionRange === 'function') {
      inpAfter.setSelectionRange(pos, pos);
    }
  }
}

async function refreshSystemGuideNow() {
  const host = document.getElementById('vfGuideHost') || _sgHostEl || document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  await system_guide(host, true);
  toast('Panduan & manifest update berhasil disinkronkan ulang!', 'success');
}

function printSystemGuide() {
  const d = _sgCache || {};
  const meta = d.meta || {};
  const secs = d.sections || [];
  const w = window.open('', '_blank', 'width=960,height=720');
  if (!w) return;
  w.document.open();
  w.document.write(`<!DOCTYPE html><html><head><title>Panduan Sistem ${esc(meta.isp_name || 'VizBill')} v${esc(meta.app_version || '')}</title><style>body{font-family:Arial,sans-serif;padding:24px;font-size:12px;color:#0f172a}h1{font-size:18px;margin-bottom:4px}h2{font-size:14px;border-bottom:1px solid #cbd5e1;padding-bottom:4px;margin-top:18px}table{width:100%;border-collapse:collapse;margin:8px 0}th,td{border:1px solid #cbd5e1;padding:6px;text-align:left;font-size:11px}th{background:#f1f5f9}.step{margin:6px 0;padding:6px 10px;background:#f8fafc;border-left:3px solid #4f46e5}</style></head><body><h1>Panduan Alur Sistem — ${esc(meta.isp_name || 'VizBill')} (v${esc(meta.app_version || '')})</h1><div>Terakhir Sinkron: ${esc(meta.generated_at || '-')} • Fingerprint #${esc(meta.fingerprint || '-')}</div>${secs.map(s => `<h2>${esc(s.title)}</h2><div>${esc(s.summary)}</div>${(s.steps || []).map(st => `<div class="step"><b>${st.no}. ${esc(st.title)}</b> (${esc(st.menu)})<br>${esc(st.desc)}</div>`).join('')}${(s.mapping_rules || []).length ? `<table><thead><tr><th>Skema</th><th>Saldo Mitra</th><th>Penagihan</th><th>Keuangan</th></tr></thead><tbody>${s.mapping_rules.map(r => `<tr><td>${esc(r.skema)}</td><td>${esc(r.saldo_mitra)}</td><td>${esc(r.penagihan)}</td><td>${esc(r.keuangan_kas)}</td></tr>`).join('')}</tbody></table>` : ''}`).join('')}<script>window.print();</script></body></html>`);
  w.document.close();
}

export const exportsMap = {
  system_guide,
  setSystemGuideCategory,
  setSystemGuideQuery,
  refreshSystemGuideNow,
  printSystemGuide,
};
