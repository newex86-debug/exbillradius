import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state } from './shared.js?v=12.70';

// =========================================================================
// 12. PENGATURAN LOGO APLIKASI & INVOICE, SISTEM, ROLE & AUDIT LOG
// =========================================================================
let _settingsTab = 'branding';
let _settingsMeta = { can_edit_settings: true, can_create_superadmin: true, users: [], roles_matrix: {}, module_catalog: {} };
let _brandingDraft = {};
let _brandingPreviewTab = 'invoice';
let _brandingSampleInvId = 0;
let _brandingSamplePromiseId = 0;
let _svgGenColor1 = '#00d4ff';
let _svgGenColor2 = '#6366f1';

function switchSettingsTab(tab) {
  _settingsTab = tab;
  navigate('settings');
}

function buildSvgPreset(style, brandName, c1, c2) {
  const cleanName = String(brandName || 'VizBill').trim().slice(0, 22) || 'VizBill';
  const initials = cleanName.split(/\s+/).map(w => w[0] || '').join('').slice(0, 2).toUpperCase() || 'VB';
  const escXml = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

  if (style === 'cyber_fiber') {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128">
      <defs><linearGradient id="g1" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="${c1}"/><stop offset="100%" stop-color="${c2}"/></linearGradient></defs>
      <rect x="6" y="6" width="116" height="116" rx="28" fill="url(#g1)"/>
      <path d="M30 52 C48 34, 80 34, 98 52" fill="none" stroke="#ffffff" stroke-width="7" stroke-linecap="round" opacity="0.45"/>
      <path d="M42 64 C54 52, 74 52, 86 64" fill="none" stroke="#ffffff" stroke-width="7" stroke-linecap="round" opacity="0.75"/>
      <text x="64" y="96" text-anchor="middle" font-family="'Plus Jakarta Sans', 'Inter', system-ui, sans-serif" font-size="38" font-weight="900" fill="#ffffff" letter-spacing="-1">${escXml(initials)}</text>
    </svg>`;
  }
  if (style === 'hex_shield') {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128">
      <defs><linearGradient id="g2" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="${c1}"/><stop offset="100%" stop-color="${c2}"/></linearGradient></defs>
      <polygon points="64,6 116,35 116,93 64,122 12,93 12,35" fill="url(#g2)"/>
      <polygon points="64,16 107,40 107,88 64,112 21,88 21,40" fill="none" stroke="#ffffff" stroke-opacity="0.32" stroke-width="3"/>
      <text x="64" y="77" text-anchor="middle" font-family="'Plus Jakarta Sans', 'Inter', system-ui, sans-serif" font-size="44" font-weight="900" fill="#ffffff">${escXml(initials)}</text>
    </svg>`;
  }
  if (style === 'corp_wordmark') {
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 360 96">
      <defs><linearGradient id="g3" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="${c1}"/><stop offset="100%" stop-color="${c2}"/></linearGradient></defs>
      <rect x="8" y="12" width="72" height="72" rx="18" fill="url(#g3)"/>
      <path d="M24 38 C35 27, 53 27, 64 38" fill="none" stroke="#ffffff" stroke-width="4.5" stroke-linecap="round" opacity="0.65"/>
      <text x="44" y="65" text-anchor="middle" font-family="'Plus Jakarta Sans', 'Inter', system-ui, sans-serif" font-size="26" font-weight="900" fill="#ffffff">${escXml(initials)}</text>
      <text x="96" y="53" font-family="'Plus Jakarta Sans', 'Inter', system-ui, sans-serif" font-size="33" font-weight="800" fill="#0f172a" letter-spacing="-0.5">${escXml(cleanName)}</text>
      <text x="97" y="74" font-family="'Plus Jakarta Sans', 'Inter', system-ui, sans-serif" font-size="12" font-weight="700" fill="${c1}" letter-spacing="2.2">FIBER OPTIC INTERNET</text>
    </svg>`;
  }
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128">
    <defs><linearGradient id="g4" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="${c1}"/><stop offset="100%" stop-color="${c2}"/></linearGradient></defs>
    <circle cx="64" cy="64" r="58" fill="url(#g4)"/>
    <circle cx="64" cy="64" r="48" fill="none" stroke="#ffffff" stroke-opacity="0.35" stroke-width="3" stroke-dasharray="6 4"/>
    <text x="64" y="78" text-anchor="middle" font-family="'Plus Jakarta Sans', 'Inter', system-ui, sans-serif" font-size="44" font-weight="900" fill="#ffffff">${escXml(initials)}</text>
  </svg>`;
}

function renderLiveBrandingPreview() {
  const stage = document.getElementById('brandingLivePreviewStage');
  if (!stage) return;
  const b = _brandingDraft || {};
  const name = b.isp_name || 'VizBill';
  const legal = b.isp_legal_name || 'PT VizBill Telekomunikasi Nusantara';
  const addr = b.isp_address || 'Jl. Jend. Sudirman Kav. 52-53, Jakarta Selatan';
  const phone = b.isp_phone || '021-5099-8800';
  const footer = b.invoice_footer || 'Terima kasih telah mempercayakan konektivitas internet Anda kepada kami.';
  const accent = b.invoice_accent_color || '#0284c7';
  const appLogo = (b.app_logo_url || '').trim();
  const invLogo = (b.invoice_logo_url || '').trim() || ((b.invoice_logo_fallback_app ?? '1') === '1' ? appLogo : '');
  const invVer = b.invoice_logo_version ? `?t=${encodeURIComponent(b.invoice_logo_version)}` : '';
  const appVer = b.app_logo_version ? `?t=${encodeURIComponent(b.app_logo_version)}` : '';
  const invLogoSrc = invLogo ? invLogo + (invLogo === appLogo ? appVer : invVer) : '';
  const invH = Math.max(16, Math.min(180, Number(b.invoice_logo_height || 56)));
  const invPos = b.invoice_logo_position || 'left';
  const showName = (b.invoice_show_name_with_logo ?? '1') === '1';
  const wmOn = (b.invoice_watermark_enabled ?? '1') === '1' && invLogoSrc !== '';
  const wmOp = (Math.max(2, Math.min(25, Number(b.invoice_watermark_opacity || 6))) / 100).toFixed(2);
  const stampLunas = (b.invoice_stamp_lunas ?? '1') === '1';
  const thermalLogo = (b.thermal_show_logo ?? '1') === '1' && invLogoSrc !== '';

  // Update live sidebar preview snippet too
  const sbMini = document.getElementById('brandingSidebarMini');
  if (sbMini) {
    sbMini.innerHTML = App.renderBrandMarkHtml(b, 'sidebar');
  }

  if (_brandingPreviewTab === 'sidebar') {
    stage.innerHTML = `
      <div style="display:grid;gap:14px;">
        <div data-theme="dark" style="background:#0b1120;border:1px solid rgba(148,163,184,0.2);border-radius:14px;padding:16px 18px;">
          <div style="font-size:10.5px;text-transform:uppercase;letter-spacing:0.1em;color:#64748b;margin-bottom:10px;font-weight:700;">Sidebar Command Center (Mode Gelap)</div>
          <div style="display:flex;align-items:center;gap:12px;padding:10px 14px;background:#0f172a;border-radius:12px;border:1px solid rgba(148,163,184,0.16);max-width:270px;">
            ${App.renderBrandMarkHtml(b, 'sidebar')}
          </div>
        </div>
        <div data-theme="light" style="background:#f1f5f9;border:1px solid rgba(15,23,42,0.12);border-radius:14px;padding:16px 18px;">
          <div style="font-size:10.5px;text-transform:uppercase;letter-spacing:0.1em;color:#475569;margin-bottom:10px;font-weight:700;">Sidebar Command Center (Mode Terang)</div>
          <div style="display:flex;align-items:center;gap:12px;padding:10px 14px;background:#ffffff;border-radius:12px;border:1px solid rgba(15,23,42,0.1);max-width:270px;color:#0f172a;">
            ${App.renderBrandMarkHtml(b, 'sidebar')}
          </div>
        </div>
        <div data-theme="dark" style="background:radial-gradient(circle at 20% 20%, #0d1b35 0%, #050811 80%);border:1px solid rgba(0,212,255,0.24);border-radius:14px;padding:20px;text-align:left;">
          <div style="font-size:10.5px;text-transform:uppercase;letter-spacing:0.1em;color:#94a3b8;margin-bottom:12px;font-weight:700;">Kartu Layar Login &amp; Portal Pelanggan</div>
          <div style="display:inline-flex;align-items:center;gap:12px;">
            ${App.renderBrandMarkHtml(b, 'auth')}
          </div>
        </div>
      </div>
    `;
    return;
  }

  if (_brandingPreviewTab === 'voucher') {
    const vtpl = b.voucher_template || 'modern';
    const vShowLogo = (b.voucher_show_logo ?? '1') === '1' && invLogoSrc !== '';
    const samples = [
      { code: 'VB84K29M', pass: 'VB84K29M', sep: false, price: 'Rp 5.000', dur: '1 Hari', pkg: 'Hotspot 24 Jam', mk: '#0284c7' },
      { code: 'VB397104', pass: 'K9P4X2', sep: true, price: 'Rp 25.000', dur: '7 Hari', pkg: 'Hotspot Weekly', mk: '#7c3aed' },
    ];
    const renderMiniVoucher = (s, idx) => {
      const vH = Math.max(11, Math.min(26, Math.round(invH * 0.25)));
      const vMaxW = Math.round(vH * 3.8);
      const lStyle = vtpl === 'thermal_mini'
        ? `height:${Math.max(10, vH - 2)}px;max-width:${vMaxW}px;width:auto;object-fit:contain;filter:grayscale(100%) contrast(160%);`
        : (vtpl === 'mikhmon' || vtpl === 'neon'
            ? `height:${vH}px;max-width:${vMaxW + 8}px;width:auto;object-fit:contain;background:rgba(255,255,255,0.92);padding:1px 3px;border-radius:3px;`
            : `height:${vH}px;max-width:${vMaxW + 12}px;width:auto;object-fit:contain;`);
      const miniLogo = vShowLogo ? `<img src="${esc(invLogoSrc)}" alt="" style="${lStyle}">` : '';
      if (vtpl === 'ticket') {
        return `
          <div style="background:#fff;color:#0f172a;border:1.5px solid #475569;border-radius:9px;display:grid;grid-template-columns:52px 1fr;overflow:hidden;">
            <div style="background:linear-gradient(180deg,${esc(accent)},#0f172a);color:#fff;border-right:2px dashed #fff;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:6px 3px;text-align:center;gap:3px;">
              <div style="font-size:8px;font-weight:800;">✂ WIFI</div>
              <div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:9px;font-weight:900;background:rgba(255,255,255,0.18);padding:2px 4px;border-radius:5px;">${s.price}</div>
              <div style="font-size:8px;opacity:.9;">${s.dur}</div>
            </div>
            <div style="padding:7px 8px;">
              <div style="display:flex;justify-content:space-between;align-items:center;font-size:9px;font-weight:800;color:${esc(accent)};border-bottom:1px dotted #cbd5e1;padding-bottom:3px;">
                <span style="display:inline-flex;align-items:center;gap:4px;">${miniLogo}${esc(name)}</span>
                <span style="color:#64748b;">Unl</span>
              </div>
              <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;padding:4px;margin:5px 0;text-align:center;">
                <div style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;font-size:12.5px;letter-spacing:1px;">${s.code}</div>
                ${s.sep ? `<div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:9px;color:#334155;">Pass: <b>${s.pass}</b></div>` : ''}
              </div>
              <div style="font-size:8px;color:#64748b;text-align:center;font-family:'JetBrains Mono',Consolas,monospace;">http://wifi.vizbill.net • #${idx + 1}</div>
            </div>
          </div>
        `;
      }
      if (vtpl === 'mikhmon') {
        return `
          <div style="background:#fff;color:#0f172a;border:1.5px solid #334155;border-radius:6px;overflow:hidden;">
            <div style="background:${s.mk};color:#fff;padding:5px 8px;display:flex;justify-content:space-between;align-items:center;font-size:9.5px;font-weight:800;border-bottom:1.5px solid #0f172a;">
              <span style="display:inline-flex;align-items:center;gap:4px;">${miniLogo}${esc(name)}</span>
              <span style="background:#fff;color:#0f172a;padding:1px 5px;border-radius:4px;font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;">${s.price}</span>
            </div>
            <div style="padding:6px 8px;">
              <div style="border:1.5px dashed ${s.mk};border-radius:5px;padding:5px;text-align:center;margin-bottom:5px;">
                <div style="font-size:7.5px;color:#64748b;text-transform:uppercase;">${s.sep ? 'Username / Password' : 'Kode Voucher'}</div>
                <div style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;font-size:13px;letter-spacing:1px;">${s.code}</div>
                ${s.sep ? `<div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:9.5px;">Pass: <b>${s.pass}</b></div>` : ''}
              </div>
              <div style="display:flex;justify-content:space-between;font-size:8.5px;color:#475569;"><span><b>${s.pkg}</b></span><span>${s.dur}</span></div>
            </div>
          </div>
        `;
      }
      if (vtpl === 'neon') {
        return `
          <div style="background:linear-gradient(145deg,#0b1120,#172554);color:#f8fafc;border:1.5px solid #38bdf8;border-radius:10px;padding:8px 10px;position:relative;overflow:hidden;">
            <div style="position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg,#00d4ff,#a855f7,#f59e0b);"></div>
            <div style="display:flex;justify-content:space-between;align-items:center;font-size:9.5px;font-weight:800;color:#38bdf8;border-bottom:1px solid rgba(148,163,184,0.22);padding-bottom:4px;">
              <span style="display:inline-flex;align-items:center;gap:4px;">${miniLogo}${esc(name)}</span>
              <span style="background:#fbbf24;color:#03111f;padding:1px 6px;border-radius:99px;font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;">${s.price}</span>
            </div>
            <div style="background:rgba(15,23,42,0.85);border:1px solid rgba(56,189,248,0.45);border-radius:7px;padding:5px;margin:6px 0;text-align:center;">
              <div style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;font-size:13.5px;color:#38bdf8;letter-spacing:1.2px;">${s.code}</div>
              ${s.sep ? `<div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:9.5px;color:#fbbf24;">Pass: <b>${s.pass}</b></div>` : ''}
            </div>
            <div style="display:flex;justify-content:space-between;font-size:8.5px;color:#cbd5e1;"><span>${s.pkg}</span><span>${s.dur} • Unl</span></div>
          </div>
        `;
      }
      if (vtpl === 'thermal_mini') {
        return `
          <div style="background:#fff;color:#000;border:1px dashed #000;border-radius:3px;padding:6px 8px;">
            <div style="display:flex;justify-content:space-between;align-items:center;font-size:9px;font-weight:800;border-bottom:1px solid #000;padding-bottom:3px;">
              <span style="display:inline-flex;align-items:center;gap:4px;">${miniLogo}${esc(name)}</span>
              <span style="border:1px solid #000;padding:0 4px;border-radius:3px;font-family:'JetBrains Mono',Consolas,monospace;">${s.price}</span>
            </div>
            <div style="border:1px solid #000;border-radius:3px;padding:4px;margin:5px 0;text-align:center;">
              <div style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;font-size:13px;letter-spacing:1px;">${s.code}</div>
              ${s.sep ? `<div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:9px;">Pass: <b>${s.pass}</b></div>` : ''}
            </div>
            <div style="display:flex;justify-content:space-between;font-size:8px;"><span><b>${s.pkg}</b></span><span>${s.dur}</span></div>
          </div>
        `;
      }
      // Default: modern
      return `
        <div style="background:#fff;color:#0f172a;border:1.5px dashed #475569;border-radius:9px;padding:8px 10px;position:relative;overflow:hidden;">
          <div style="position:absolute;top:0;left:0;right:0;height:3.5px;background:${esc(accent)};"></div>
          <div style="display:flex;justify-content:space-between;align-items:center;font-size:9.5px;font-weight:800;color:${esc(accent)};border-bottom:1px solid #e2e8f0;padding-bottom:4px;margin-top:2px;">
            <span style="display:inline-flex;align-items:center;gap:4px;">${miniLogo}${esc(name)}</span>
            <span style="background:${esc(accent)};color:#fff;padding:1px 6px;border-radius:99px;font-family:'JetBrains Mono',Consolas,monospace;">${s.price}</span>
          </div>
          <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:7px;padding:5px;margin:6px 0;text-align:center;">
            <div style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;font-size:13.5px;letter-spacing:1.2px;">${s.code}</div>
            ${s.sep ? `<div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:9.5px;color:#334155;">Pass: <b>${s.pass}</b></div>` : ''}
          </div>
          <div style="display:flex;justify-content:space-between;font-size:8.5px;color:#475569;"><span><b>${s.pkg}</b></span><span>${s.dur} • Unl</span></div>
        </div>
      `;
    };
    stage.innerHTML = `
      <div style="background:#f1f5f9;border-radius:14px;padding:14px;border:1px solid var(--border);">
        <div style="font-size:10px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:0.06em;margin-bottom:10px;display:flex;justify-content:space-between;">
          <span>Preview Lembar Cetak Voucher (${esc(vtpl)})</span>
          <span>Siap 3 / 4 / 5 Kolom</span>
        </div>
        <div style="display:grid;grid-template-columns:1fr;gap:10px;">
          ${samples.map((s, i) => renderMiniVoucher(s, i)).join('')}
        </div>
      </div>
    `;
    return;
  }

  if (_brandingPreviewTab === 'thermal') {
  const thPreviewH = Math.max(12, Math.min(96, Math.round(invH * 0.65)));
    stage.innerHTML = `
      <div class="brand-preview-thermal">
        ${thermalLogo ? `<div style="text-align:center;margin-bottom:6px;"><img src="${esc(invLogoSrc)}" alt="" style="max-height:${thPreviewH}px;max-width:175px;width:auto;object-fit:contain;filter:grayscale(100%) contrast(155%);"></div>` : ''}
        <div style="text-align:center;font-weight:800;font-size:12px;">${esc(name)}</div>
        <div style="text-align:center;font-size:9.5px;color:#475569;">${esc(phone)}</div>
        <div style="border-top:1px dashed #0f172a;margin:7px 0;"></div>
        <div style="display:flex;justify-content:space-between;"><span>No Inv:</span><b>INV/202612/1141</b></div>
        <div style="display:flex;justify-content:space-between;"><span>Nama:</span><span>Budi Santoso</span></div>
        <div style="display:flex;justify-content:space-between;"><span>Periode:</span><span>2026-12</span></div>
        <div style="border-top:1px dashed #0f172a;margin:7px 0;"></div>
        <div style="font-weight:700;">VizHome Ultra 50 Mbps</div>
        <div style="display:flex;justify-content:space-between;"><span>Tagihan</span><span>Rp 345.000</span></div>
        <div style="display:flex;justify-content:space-between;"><span>PPN 11%</span><span>Rp 37.950</span></div>
        <div style="border-top:1px dashed #0f172a;margin:7px 0;"></div>
        <div style="display:flex;justify-content:space-between;font-weight:800;font-size:12px;"><span>TOTAL</span><span>Rp 382.950</span></div>
        <div style="display:flex;justify-content:space-between;"><span>STATUS</span><b>LUNAS</b></div>
        <div style="border-top:1px dashed #0f172a;margin:7px 0;"></div>
        <div style="text-align:center;font-size:9.5px;">Terima kasih atas kepercayaan Anda!</div>
      </div>
    `;
    return;
  }

  // Default: Miniature A4 Invoice Live Preview (supports all 5 templates)
  const invTpl = b.invoice_template || 'modern';
  const isDarkHdr = invTpl === 'corporate' || invTpl === 'executive';
  const invTone = b.invoice_logo_tone || b.app_logo_tone || 'balanced';
  const scaledH = Math.max(12, Math.round(invH * (invTpl === 'compact' ? 0.64 : 0.72)));
  const invMaxW = invPos === 'left' ? Math.max(230, Math.round(scaledH * 5.2)) : Math.max(300, Math.round(scaledH * 5.5));
  const logoImg = invLogoSrc
    ? (isDarkHdr
        ? `<div style="background:rgba(255,255,255,0.95);padding:3px 6px;border-radius:6px;display:inline-flex;max-width:100%;"><img class="brand-logo-img" data-logo-tone="${esc(invTone)}" onload="App.adaptLogoContrast(this)" src="${esc(invLogoSrc)}" alt="" style="height:${scaledH}px;max-width:min(100%,${invMaxW}px);width:auto;object-fit:contain;display:block;"></div>`
        : `<img class="brand-logo-img" data-logo-tone="${esc(invTone)}" onload="App.adaptLogoContrast(this)" src="${esc(invLogoSrc)}" alt="" style="height:${scaledH}px;max-width:min(100%,${invMaxW}px);width:auto;object-fit:contain;display:block;">`)
    : '';
  const tNameCol = isDarkHdr ? '#ffffff' : '#0f172a';
  const tMetaCol = isDarkHdr ? 'rgba(255,255,255,0.85)' : '#475569';
  const tAddrCol = isDarkHdr ? 'rgba(255,255,255,0.7)' : '#64748b';
  const textBlock = `<div style="min-width:0;">
    ${(showName || !invLogoSrc) ? `<div style="font-size:${invTpl === 'compact' ? '13px' : '15px'};font-weight:800;color:${tNameCol};line-height:1.15;">${esc(name)}</div>` : ''}
    <div style="font-size:9px;color:${tMetaCol};margin-top:2px;">${esc(legal)}</div>
    <div style="font-size:8.5px;color:${tAddrCol};margin-top:1px;">${esc(addr)}</div>
  </div>`;

  let kopBrandHtml = textBlock;
  if (invLogoSrc) {
    if (invPos === 'top') kopBrandHtml = `<div style="display:flex;flex-direction:column;gap:5px;align-items:flex-start;">${logoImg}${textBlock}</div>`;
    else if (invPos === 'center') kopBrandHtml = `<div style="display:flex;flex-direction:column;gap:5px;align-items:center;text-align:center;width:100%;">${logoImg}${textBlock}</div>`;
    else kopBrandHtml = `<div style="display:flex;align-items:center;gap:9px;">${logoImg}${textBlock}</div>`;
  }

  const topBarStyle = invTpl === 'corporate'
    ? 'display:none;'
    : invTpl === 'minimal'
      ? 'height:2px;background:#0f172a;'
      : invTpl === 'executive'
        ? `height:4px;background:linear-gradient(90deg, #f59e0b, ${esc(accent)}, #10b981);`
        : `height:5px;background:linear-gradient(90deg, ${esc(accent)}, #6366f1, #eab308);`;

  const hdrBg = invTpl === 'corporate'
    ? `background:${esc(accent)};color:#fff;margin:-18px -18px 12px;padding:14px 18px;border-bottom:3px solid #0f172a;`
    : invTpl === 'executive'
      ? 'background:linear-gradient(135deg,#0f172a,#1e293b);color:#fff;margin:-18px -18px 12px;padding:15px 18px;border-bottom:2.5px solid #f59e0b;'
      : invTpl === 'minimal'
        ? 'border-bottom:1px solid #0f172a;padding-bottom:10px;margin-bottom:12px;'
        : 'border-bottom:1.5px solid #e2e8f0;padding-bottom:12px;margin-bottom:12px;';

  const invTitleStyle = invTpl === 'executive'
    ? 'font-size:17px;font-weight:800;color:#fbbf24;letter-spacing:0.08em;'
    : invTpl === 'corporate'
      ? 'font-size:17px;font-weight:800;color:#ffffff;letter-spacing:0.08em;'
      : invTpl === 'minimal'
        ? 'font-size:19px;font-weight:300;color:#0f172a;letter-spacing:0.16em;'
        : `font-size:17px;font-weight:800;color:${esc(accent)};letter-spacing:0.04em;`;

  const thBg = invTpl === 'corporate' ? 'background:#0f172a;color:#fff;'
    : invTpl === 'executive' ? 'background:#1e293b;color:#f8fafc;'
    : invTpl === 'minimal' ? 'background:transparent;color:#0f172a;border-top:1.5px solid #0f172a;border-bottom:1.5px solid #0f172a;'
    : 'background:#f1f5f9;color:#475569;';

  const grandStyle = invTpl === 'executive'
    ? 'background:linear-gradient(135deg,#0f172a,#1e293b);color:#fbbf24;padding:7px 10px;border-radius:8px;margin-top:6px;'
    : invTpl === 'minimal'
      ? 'border-top:1.5px solid #0f172a;border-bottom:3px double #0f172a;padding:6px 0;color:#0f172a;'
      : `border-top:1.5px solid #0f172a;padding-top:7px;color:${esc(accent)};`;

  stage.innerHTML = `
    <div class="brand-preview-paper" style="${invTpl === 'compact' ? 'padding:14px;' : ''}">
      <div style="position:absolute;top:0;left:0;right:0;${topBarStyle}"></div>
      ${wmOn ? `<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;z-index:0;"><img src="${esc(invLogoSrc)}" alt="" style="width:190px;max-width:65%;max-height:190px;object-fit:contain;opacity:${wmOp};transform:rotate(-20deg);filter:grayscale(40%);"></div>` : ''}
      ${stampLunas ? `<div style="position:absolute;right:20px;bottom:64px;border:3px solid rgba(22,163,74,0.28);color:rgba(22,163,74,0.28);font-size:18px;font-weight:900;letter-spacing:0.14em;padding:3px 10px;border-radius:8px;transform:rotate(-16deg);pointer-events:none;z-index:2;">LUNAS</div>` : ''}
      <div style="position:relative;z-index:1;">
        <div style="display:flex;${invPos === 'center' ? 'flex-direction:column;align-items:center;gap:8px;' : 'justify-content:space-between;align-items:flex-start;gap:10px;'}${hdrBg}">
          ${kopBrandHtml}
          <div style="text-align:${invPos === 'center' ? 'center' : 'right'};flex-shrink:0;">
            <div style="${invTitleStyle}">INVOICE</div>
            <div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:10px;font-weight:700;color:${isDarkHdr ? 'rgba(255,255,255,0.9)' : '#334155'};">INV/202612/1141</div>
            <span style="display:inline-block;margin-top:4px;padding:2px 8px;border-radius:99px;font-size:8.5px;font-weight:800;background:#dcfce7;color:#15803d;border:1px solid #16a34a;">✓ LUNAS / PAID</span>
          </div>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:${invTpl === 'compact' ? '9.5px' : '10.5px'};margin-bottom:10px;${invTpl === 'corporate' || invTpl === 'compact' ? 'background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;padding:7px 9px;' : ''}">
          <div style="${invTpl === 'executive' ? `border-left:3px solid ${esc(accent)};padding-left:8px;` : ''}">
            <div style="font-size:8px;color:#64748b;font-weight:700;text-transform:uppercase;">Ditagihkan Kepada</div>
            <div style="font-weight:800;font-size:11.5px;">PT Nusantara Digital</div>
            <div style="color:#64748b;font-size:9px;">NXB-2026-0001 • Kemang</div>
          </div>
          <div style="text-align:right;color:#475569;font-size:9.5px;${invTpl === 'executive' ? 'background:#fffbeb;border-left:3px solid #f59e0b;padding:4px 8px;text-align:left;border-radius:0 6px 6px 0;' : ''}">
            <div><b>Periode:</b> 2026-12</div>
            <div><b>Jatuh Tempo:</b> <span style="color:#dc2626;font-weight:700;">2026-12-10</span></div>
          </div>
        </div>
        <table style="width:100%;border-collapse:collapse;font-size:${invTpl === 'compact' ? '9px' : '10px'};margin-bottom:10px;${invTpl === 'corporate' ? 'border:1px solid #cbd5e1;' : ''}">
          <thead><tr style="${thBg}"><th style="text-align:left;padding:5px 7px;">Layanan</th><th style="text-align:right;padding:5px 7px;">Jumlah</th></tr></thead>
          <tbody>
            <tr style="border-bottom:1px solid #e2e8f0;"><td style="padding:6px 7px;${invTpl === 'corporate' ? 'border:1px solid #cbd5e1;' : ''}"><b>VizBiz Pro 200 Mbps</b></td><td style="text-align:right;padding:6px 7px;font-family:'JetBrains Mono',Consolas,monospace;${invTpl === 'corporate' ? 'border:1px solid #cbd5e1;' : ''}">Rp 1.450.000</td></tr>
            <tr style="border-bottom:1px solid #e2e8f0;"><td style="padding:5px 7px;color:#475569;${invTpl === 'corporate' ? 'border:1px solid #cbd5e1;' : ''}">PPN (11%)</td><td style="text-align:right;padding:5px 7px;font-family:'JetBrains Mono',Consolas,monospace;${invTpl === 'corporate' ? 'border:1px solid #cbd5e1;' : ''}">Rp 159.500</td></tr>
          </tbody>
        </table>
        ${invTpl === 'compact' ? `
          <div style="display:grid;grid-template-columns:1.2fr 1fr;gap:8px;align-items:center;">
            <div style="padding:6px 8px;border-radius:6px;background:#f8fafc;border:1px solid #e2e8f0;font-size:8px;color:#475569;">${esc(footer)}</div>
            <div style="display:flex;justify-content:space-between;align-items:center;font-weight:800;font-size:11.5px;${grandStyle}"><span>TOTAL</span><span style="font-family:'JetBrains Mono',Consolas,monospace;">Rp 1.609.500</span></div>
          </div>
        ` : `
          <div style="display:flex;justify-content:space-between;align-items:center;font-weight:800;font-size:12.5px;${grandStyle}">
            <span>TOTAL TAGIHAN</span>
            <span style="font-family:'JetBrains Mono',Consolas,monospace;">Rp 1.609.500</span>
          </div>
          <div style="margin-top:10px;padding:7px 9px;border-radius:${invTpl === 'minimal' ? '0' : '8px'};background:${invTpl === 'minimal' ? '#fff' : '#f8fafc'};border:${invTpl === 'minimal' ? 'none;border-top:1px solid #cbd5e1' : '1px solid #e2e8f0'};font-size:8.5px;color:#475569;">
            ${esc(footer)}
          </div>
        `}
        ${invTpl === 'corporate' ? `
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:10px;padding-top:8px;border-top:1px dashed #cbd5e1;text-align:center;font-size:8px;color:#475569;">
            <div><div>Diterima Oleh</div><div style="height:18px;"></div><b>Pelanggan</b></div>
            <div><div>Hormat Kami</div><div style="height:18px;"></div><b>Finance Billing</b></div>
          </div>
        ` : ''}
      </div>
    </div>
  `;
}

function setBrandingPreviewTab(tab) {
  _brandingPreviewTab = tab;
  document.querySelectorAll('[data-bprev-tab]').forEach(btn => {
    const active = btn.getAttribute('data-bprev-tab') === tab;
    btn.className = `btn ${active ? 'btn-primary' : 'btn-ghost'} btn-sm`;
  });
  renderLiveBrandingPreview();
}

let _brandingAutoSaveTimer = null;
let _brandingSaveSeq = 0;

function autoSaveBrandingStyle() {
  if (_brandingAutoSaveTimer) clearTimeout(_brandingAutoSaveTimer);
  _brandingAutoSaveTimer = setTimeout(async () => {
    const seq = ++_brandingSaveSeq;
    try {
      const payload = {
        app_logo_height: String(_brandingDraft.app_logo_height ?? '36'),
        app_logo_radius: String(_brandingDraft.app_logo_radius ?? '10'),
        app_logo_mode: _brandingDraft.app_logo_mode || 'icon_and_text',
        app_logo_bg: _brandingDraft.app_logo_bg || 'transparent',
        invoice_logo_height: String(_brandingDraft.invoice_logo_height ?? '56'),
        invoice_logo_position: _brandingDraft.invoice_logo_position || 'left',
        invoice_watermark_opacity: String(_brandingDraft.invoice_watermark_opacity ?? '6'),
      };
      const res = await api('branding_save', { method: 'POST', body: { branding: payload } });
      if (seq !== _brandingSaveSeq) return;
      if (res.data) {
        _brandingDraft = { ..._brandingDraft, ...res.data };
        App.applyBranding(res.data);
      }
      ['logoSaveHint', 'invLogoSaveHint'].forEach(hid => {
        const stEl = document.getElementById(hid);
        if (stEl) {
          stEl.textContent = '✓ Tersimpan otomatis';
          setTimeout(() => { if (stEl) stEl.textContent = ''; }, 1800);
        }
      });
    } catch (err) {
      toast(err.message || 'Gagal menyimpan ukuran logo', 'error');
    }
  }, 320);
}

function setLogoPreset(key, val, minVal, maxVal) {
  const next = Math.max(minVal, Math.min(maxVal, Math.round(Number(val))));
  const rangeEl = document.querySelector(`input[name="${key}"]`);
  const numEl = document.getElementById(key === 'app_logo_height' ? 'numAppLogoHeight' : 'numInvLogoHeight');
  if (rangeEl) rangeEl.value = String(next);
  if (numEl) numEl.value = String(next);
  updateBrandingDraft(key, next);
  autoSaveBrandingStyle();
}

function adjustLogoSize(key, delta, minVal, maxVal) {
  const cur = Number(_brandingDraft[key] ?? (key === 'app_logo_height' ? 36 : 56));
  setLogoPreset(key, cur + Number(delta), minVal, maxVal);
}

function updateBrandingDraft(key, val) {
  let cleanVal = val;
  if (key === 'app_logo_height') {
    const n = Math.max(14, Math.min(120, Math.round(Number(val || 36))));
    cleanVal = n;
    const el = document.getElementById('lblAppLogoHeight');
    if (el) el.textContent = `${n} px`;
    const rEl = document.querySelector('input[name="app_logo_height"]');
    const nEl = document.getElementById('numAppLogoHeight');
    if (rEl && Number(rEl.value) !== n) rEl.value = String(n);
    if (nEl && document.activeElement !== nEl && Number(nEl.value) !== n) nEl.value = String(n);
    if (_brandingPreviewTab !== 'sidebar') setBrandingPreviewTab('sidebar');
  }
  _brandingDraft[key] = String(cleanVal);
  if (key === 'app_logo_radius') {
    const el = document.getElementById('lblAppLogoRadius');
    if (el) el.textContent = `${cleanVal} px`;
  }
  if (key === 'invoice_logo_height') {
    const n = Math.max(16, Math.min(180, Math.round(Number(val || 56))));
    cleanVal = n;
    _brandingDraft[key] = String(n);
    const el = document.getElementById('lblInvLogoHeight');
    if (el) el.textContent = `${n} px`;
    const rEl = document.querySelector('input[name="invoice_logo_height"]');
    const nEl = document.getElementById('numInvLogoHeight');
    if (rEl && Number(rEl.value) !== n) rEl.value = String(n);
    if (nEl && document.activeElement !== nEl && Number(nEl.value) !== n) nEl.value = String(n);
    if (_brandingPreviewTab === 'sidebar') setBrandingPreviewTab('invoice');
  }
  if (['app_logo_height', 'app_logo_radius', 'app_logo_mode', 'app_logo_bg', 'isp_name', 'isp_tagline'].includes(key)) {
    App.applyBranding(_brandingDraft);
  }
  if (key === 'invoice_watermark_opacity') {
    const el = document.getElementById('lblWmOpacity');
    if (el) el.textContent = `${val}%`;
  }
  if (key === 'invoice_accent_color') {
    const picker = document.getElementById('invAccentPicker');
    if (picker && picker.value !== val) picker.value = val;
    document.querySelectorAll('.swatch-btn').forEach(b => b.classList.toggle('active', b.dataset.color === val));
  }
  if (key === 'invoice_template') {
    const hid = document.getElementById('invTemplateInput');
    if (hid) hid.value = val;
    document.querySelectorAll('[data-inv-tpl]').forEach(card => {
      const active = card.getAttribute('data-inv-tpl') === val;
      card.style.borderColor = active ? 'var(--accent)' : 'var(--border)';
      card.style.background = active ? 'rgba(56,189,248,0.12)' : 'var(--bg-elevated)';
    });
    if (_brandingPreviewTab !== 'invoice') setBrandingPreviewTab('invoice');
  }
  if (key === 'voucher_template') {
    const hid = document.getElementById('vcrTemplateInput');
    if (hid) hid.value = val;
    document.querySelectorAll('[data-vcr-tpl]').forEach(card => {
      const active = card.getAttribute('data-vcr-tpl') === val;
      card.style.borderColor = active ? 'var(--accent)' : 'var(--border)';
      card.style.background = active ? 'rgba(56,189,248,0.12)' : 'var(--bg-elevated)';
    });
    if (_brandingPreviewTab !== 'voucher') setBrandingPreviewTab('voucher');
  }
  renderLiveBrandingPreview();
}

async function uploadBrandingFile(slot, file) {
  if (!file) return;
  if (file.size > 2 * 1024 * 1024) {
    toast('Ukuran file terlalu besar. Maksimal 2 MB.', 'error');
    return;
  }
  const fd = new FormData();
  fd.append('slot', slot);
  fd.append('logo', file);
  try {
    toast('Mengunggah & memverifikasi logo...', 'info');
    const res = await App.uploadFile('branding_upload', fd);
    if (res.data && res.data.branding) {
      _brandingDraft = { ...res.data.branding };
      App.applyBranding(res.data.branding);
    }
    toast(res.message, 'success');
    navigate('settings');
  } catch (err) {
    toast(err.message, 'error');
  }
}

async function resetBrandingSlot(slot) {
  if (!confirm('Reset logo ini kembali ke tampilan default?')) return;
  try {
    const res = await api('branding_delete', { method: 'POST', body: { slot } });
    if (res.data && res.data.branding) {
      _brandingDraft = { ...res.data.branding };
      App.applyBranding(res.data.branding);
    }
    toast(res.message, 'info');
    navigate('settings');
  } catch (err) { toast(err.message, 'error'); }
}

async function copyAppLogoToInvoice() {
  try {
    const res = await api('branding_copy_to_invoice', { method: 'POST', body: {} });
    if (res.data && res.data.branding) {
      _brandingDraft = { ...res.data.branding };
      App.applyBranding(res.data.branding);
    }
    toast(res.message, 'success');
    navigate('settings');
  } catch (err) { toast(err.message, 'error'); }
}

function refreshSvgGeneratorPreviews() {
  const nameInput = document.getElementById('svgGenBrandName');
  const c1Input = document.getElementById('svgGenColor1');
  const c2Input = document.getElementById('svgGenColor2');
  const brandName = (nameInput && nameInput.value) || _brandingDraft.isp_name || 'VizBill';
  _svgGenColor1 = (c1Input && c1Input.value) || _svgGenColor1;
  _svgGenColor2 = (c2Input && c2Input.value) || _svgGenColor2;

  ['cyber_fiber', 'hex_shield', 'corp_wordmark', 'circle_mono'].forEach(style => {
    const box = document.getElementById(`svgPresetBox_${style}`);
    if (box) box.innerHTML = buildSvgPreset(style, brandName, _svgGenColor1, _svgGenColor2);
  });
}

async function applyGeneratedSvg(style, slot) {
  const nameInput = document.getElementById('svgGenBrandName');
  const brandName = (nameInput && nameInput.value) || _brandingDraft.isp_name || 'VizBill';
  const svg = buildSvgPreset(style, brandName, _svgGenColor1, _svgGenColor2);
  const b64 = btoa(unescape(encodeURIComponent(svg)));
  const dataUri = `data:image/svg+xml;base64,${b64}`;
  try {
    toast('Menerapkan logo vektor SVG...', 'info');
    const res = await api('branding_upload', {
      method: 'POST',
      body: { slot, data_uri: dataUri, filename: `${style}_${slot}.svg` },
    });
    if (res.data && res.data.branding) {
      _brandingDraft = { ...res.data.branding };
      App.applyBranding(res.data.branding);
    }
    toast(res.message, 'success');
    navigate('settings');
  } catch (err) { toast(err.message, 'error'); }
}

async function saveBrandingForm(e) {
  e.preventDefault();
  const form = e.target;
  const payload = {
    isp_name: form.isp_name.value.trim(),
    isp_tagline: form.isp_tagline.value.trim(),
    app_logo_mode: form.app_logo_mode.value,
    app_logo_height: form.app_logo_height.value,
    app_logo_radius: form.app_logo_radius.value,
    app_logo_bg: form.app_logo_bg.value,
    invoice_template: form.invoice_template ? form.invoice_template.value : (_brandingDraft.invoice_template || 'modern'),
    voucher_template: form.voucher_template ? form.voucher_template.value : (_brandingDraft.voucher_template || 'modern'),
    invoice_logo_position: form.invoice_logo_position.value,
    invoice_logo_height: form.invoice_logo_height.value,
    invoice_accent_color: form.invoice_accent_color.value,
    invoice_logo_fallback_app: form.invoice_logo_fallback_app.checked ? '1' : '0',
    invoice_show_name_with_logo: form.invoice_show_name_with_logo.checked ? '1' : '0',
    invoice_watermark_enabled: form.invoice_watermark_enabled.checked ? '1' : '0',
    invoice_watermark_opacity: form.invoice_watermark_opacity.value,
    invoice_stamp_lunas: form.invoice_stamp_lunas.checked ? '1' : '0',
    thermal_show_logo: form.thermal_show_logo.checked ? '1' : '0',
    voucher_show_logo: form.voucher_show_logo.checked ? '1' : '0',
    invoice_footer: form.invoice_footer.value.trim(),
  };
  try {
    const res = await api('branding_save', { method: 'POST', body: { branding: payload } });
    if (res.data) {
      _brandingDraft = { ...res.data };
      App.applyBranding(res.data);
    }
    toast(res.message, 'success');
    renderLiveBrandingPreview();
  } catch (err) { toast(err.message, 'error'); }
}

function bindLogoDropzone(zoneId, inputId, slot) {
  const zone = document.getElementById(zoneId);
  const input = document.getElementById(inputId);
  if (!zone || !input) return;
  input.addEventListener('click', (e) => e.stopPropagation());
  input.addEventListener('change', () => {
    const file = input.files && input.files[0];
    input.value = '';
    if (file) uploadBrandingFile(slot, file);
  });
  ['dragenter', 'dragover'].forEach(ev => {
    zone.addEventListener(ev, (e) => { e.preventDefault(); e.stopPropagation(); zone.classList.add('dragover'); });
  });
  ['dragleave', 'drop'].forEach(ev => {
    zone.addEventListener(ev, (e) => { e.preventDefault(); e.stopPropagation(); zone.classList.remove('dragover'); });
  });
  zone.addEventListener('drop', (e) => {
    const file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
    if (file) uploadBrandingFile(slot, file);
  });
}

async function settings(el) {
  const res = await api('settings');
  const d = res.data || {};
  const st = d.settings || {};
  const b = d.branding || st;
  _settingsMeta = {
    can_edit_settings: d.can_edit_settings !== false,
    can_create_superadmin: Boolean(d.can_create_superadmin),
    unlinked_employees: d.unlinked_employees || [],
    users: d.users || [],
    roles_matrix: d.roles_matrix || {},
    module_catalog: d.module_catalog || {},
  };
  _brandingDraft = { ...b };
  _brandingSampleInvId = Number(d.sample_invoice_id || 0);
  _brandingSamplePromiseId = Number(d.sample_promise_id || 0);
  const users = d.users || [];
  const audits = d.audits || [];
  const sys = d.system || {};

  const tabBtn = (id, label) =>
    `<button class="btn ${_settingsTab === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchSettingsTab('${id}')">${label}</button>`;

  let tabHtml = '';

  if (_settingsTab === 'branding') {
    const appUrl = (b.app_logo_url || '').trim();
    const invUrl = (b.invoice_logo_url || '').trim();
    const favUrl = (b.app_favicon_url || '').trim();
    const effInvUrl = (b.effective_invoice_logo || '').trim();
    const appSrc = appUrl ? appUrl + (b.app_logo_version ? `?t=${b.app_logo_version}` : '') : '';
    const invSrc = invUrl ? invUrl + (b.invoice_logo_version ? `?t=${b.invoice_logo_version}` : '') : '';
    const favSrc = favUrl ? favUrl + `?t=${Date.now()}` : '';
    const swatches = ['#0284c7', '#1e3a8a', '#059669', '#b45309', '#be123c', '#7c3aed', '#0f172a'];

    tabHtml = `
      <div class="ai-banner" style="margin-bottom:18px;">
        <div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <span class="badge badge-info">BRANDING STUDIO PRO</span>
            <span class="badge ${appUrl ? 'badge-success' : 'badge-warning'}">${appUrl ? '✓ Logo Aplikasi Kustom Aktif' : '● Logo Aplikasi Default'}</span>
            <span class="badge ${invUrl ? 'badge-success' : (effInvUrl ? 'badge-info' : 'badge-warning')}">${invUrl ? '✓ Logo Invoice Khusus Aktif' : (effInvUrl ? '↳ Invoice Mewarisi Logo Aplikasi' : '● Kop Invoice Teks')}</span>
          </div>
          <div class="text-secondary" style="font-size:12.5px;margin-top:6px;">
            Atur terpisah <b>Logo Aplikasi</b> (Sidebar, Login, Portal Pelanggan, Checkout, Favicon) dan <b>Logo Invoice</b> (Kop A4, Struk Thermal 58mm, Surat Janji Bayar, Slip Gaji &amp; Voucher).
          </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          ${_brandingSampleInvId ? `<a class="btn btn-primary btn-sm" href="print.php?type=invoice&invoice_id=${_brandingSampleInvId}" target="_blank">🖨 Uji Cetak Invoice A4</a>` : ''}
          ${_brandingSampleInvId ? `<a class="btn btn-ghost btn-sm" href="print.php?type=thermal&invoice_id=${_brandingSampleInvId}" target="_blank">🧾 Uji Struk 58mm</a>` : ''}
          ${_brandingSamplePromiseId ? `<a class="btn btn-ghost btn-sm" href="print.php?type=promise&promise_id=${_brandingSamplePromiseId}" target="_blank">📜 Uji Surat Janji</a>` : ''}
        </div>
      </div>

      <!-- 3 SLOT UPLOAD DRAG & DROP -->
      <div class="grid-3" style="margin-bottom:20px;">
        <!-- SLOT 1: LOGO APLIKASI -->
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <div>
              <div style="font-weight:800;font-size:14.5px;">🖥 Logo Aplikasi</div>
              <div class="text-muted" style="font-size:11.5px;">Sidebar, Login, Portal &amp; Checkout</div>
            </div>
            <span class="badge ${appUrl ? 'badge-success' : 'badge-muted'}">${appUrl ? 'Aktif' : 'Default'}</span>
          </div>
          <div id="dropAppLogo" class="logo-dropzone" onclick="document.getElementById('fileAppLogo').click()">
            <input id="fileAppLogo" type="file" accept=".png,.svg,.webp,.jpg,.jpeg,image/png,image/svg+xml,image/webp,image/jpeg" style="display:none;">
            <div class="alpha-checker">
              ${appSrc
                ? `<img src="${esc(appSrc)}" alt="Logo Aplikasi" style="max-height:70px;max-width:100%;object-fit:contain;">`
                : `<div style="text-align:center;color:var(--text-muted);font-size:12px;"><div style="font-size:24px;margin-bottom:4px;">⬆</div>Tarik &amp; lepas file PNG / SVG / WebP<br><span style="font-size:10.5px;">atau klik untuk memilih (maks 2 MB)</span></div>`
              }
            </div>
            <div style="font-size:11px;color:var(--text-secondary);text-align:center;margin-top:8px;">Rekomendasi: PNG transparan atau SVG vektor</div>
          </div>
          <div style="display:flex;gap:8px;margin-top:12px;">
            <button type="button" class="btn btn-primary btn-sm" style="flex:1;" onclick="document.getElementById('fileAppLogo').click()">📤 Unggah Logo Aplikasi</button>
            ${appUrl ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.resetBrandingSlot('app_logo')">Reset</button>` : ''}
          </div>
        </div>

        <!-- SLOT 2: LOGO INVOICE & DOKUMEN CETAK -->
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <div>
              <div style="font-weight:800;font-size:14.5px;">🧾 Logo Invoice &amp; Cetak</div>
              <div class="text-muted" style="font-size:11.5px;">Invoice A4, Thermal 58mm, Surat Janji, Slip Gaji</div>
            </div>
            <span class="badge ${invUrl ? 'badge-success' : (effInvUrl ? 'badge-info' : 'badge-muted')}">${invUrl ? 'Khusus' : (effInvUrl ? 'Auto-Inherit' : 'Teks')}</span>
          </div>
          <div id="dropInvoiceLogo" class="logo-dropzone" onclick="document.getElementById('fileInvoiceLogo').click()">
            <input id="fileInvoiceLogo" type="file" accept=".png,.svg,.webp,.jpg,.jpeg,image/png,image/svg+xml,image/webp,image/jpeg" style="display:none;">
            <div class="alpha-checker light-bg">
              ${invSrc
                ? `<img src="${esc(invSrc)}" alt="Logo Invoice" style="max-height:70px;max-width:100%;object-fit:contain;">`
                : (effInvUrl
                  ? `<div style="text-align:center;"><img src="${esc(appSrc)}" alt="" style="max-height:54px;max-width:100%;object-fit:contain;opacity:0.8;"><div style="font-size:10px;color:#0284c7;font-weight:700;margin-top:4px;">Otomatis memakai Logo Aplikasi</div></div>`
                  : `<div style="text-align:center;color:#475569;font-size:12px;"><div style="font-size:24px;margin-bottom:4px;">📄</div>Tarik &amp; lepas Logo Kop Putih/Gelap<br><span style="font-size:10.5px;">Optimal di kertas putih A4 &amp; Thermal</span></div>`)
              }
            </div>
            <div style="font-size:11px;color:var(--text-secondary);text-align:center;margin-top:8px;">Cocok untuk logo warna gelap khusus kertas putih</div>
          </div>
          <div style="display:flex;gap:6px;margin-top:12px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-sm" style="flex:1;" onclick="document.getElementById('fileInvoiceLogo').click()">📤 Unggah</button>
            ${appUrl ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyAppLogoToInvoice()" title="Salin Logo Aplikasi menjadi Logo Invoice">📋 Salin App</button>` : ''}
            ${invUrl ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.resetBrandingSlot('invoice_logo')">Reset</button>` : ''}
          </div>
        </div>

        <!-- SLOT 3: FAVICON TAB BROWSER -->
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <div>
              <div style="font-weight:800;font-size:14.5px;">🌐 Favicon Tab Browser</div>
              <div class="text-muted" style="font-size:11.5px;">Ikon kecil di tab Chrome/Edge &amp; Bookmark</div>
            </div>
            <span class="badge ${favUrl ? 'badge-success' : 'badge-info'}">${favUrl ? 'Khusus' : 'Auto'}</span>
          </div>
          <div id="dropFavicon" class="logo-dropzone" onclick="document.getElementById('fileFavicon').click()">
            <input id="fileFavicon" type="file" accept=".png,.svg,.ico,.webp,image/png,image/svg+xml,image/x-icon" style="display:none;">
            <div class="alpha-checker">
              ${favSrc
                ? `<img src="${esc(favSrc)}" alt="Favicon" style="width:52px;height:52px;object-fit:contain;">`
                : `<div style="text-align:center;color:var(--text-muted);font-size:12px;"><div style="font-size:24px;margin-bottom:4px;">✦</div>Unggah ikon kotak 64×64 (PNG/SVG/ICO)<br><span style="font-size:10.5px;">Kosongkan untuk otomatis ikut Logo Aplikasi</span></div>`
              }
            </div>
            <div style="font-size:11px;color:var(--text-secondary);text-align:center;margin-top:8px;">Aktif di Admin Panel, Portal &amp; Checkout</div>
          </div>
          <div style="display:flex;gap:8px;margin-top:12px;">
            <button type="button" class="btn btn-ghost btn-sm" style="flex:1;" onclick="document.getElementById('fileFavicon').click()">📤 Unggah Favicon</button>
            ${favUrl ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.resetBrandingSlot('app_favicon')">Reset</button>` : ''}
          </div>
        </div>
      </div>

      <!-- PANEL KONFIGURASI PRESISI + LIVE INTERACTIVE PREVIEW -->
      <div class="grid-12" style="margin-bottom:20px;">
        <div class="card">
          <div class="card-header">
            <div>
              <h3 class="card-title">⚙ Kontrol Presisi Tata Letak Logo &amp; Dokumen</h3>
              <div class="card-subtitle">Setiap perubahan langsung terlihat di Live Preview sebelah kanan</div>
            </div>
          </div>

          <form id="brandingStyleForm">
            <div style="font-size:11.5px;font-weight:800;color:var(--accent);text-transform:uppercase;letter-spacing:0.08em;margin-bottom:10px;">A. Gaya Logo Aplikasi (Sidebar, Login &amp; Portal)</div>
            <div class="form-grid" style="margin-bottom:16px;">
              <div class="form-group">
                <label class="form-label">Nama Brand Aplikasi</label>
                <input class="input" name="isp_name" value="${esc(b.isp_name || 'VizBill')}" oninput="Views.updateBrandingDraft('isp_name', this.value)">
              </div>
              <div class="form-group">
                <label class="form-label">Tagline / Subjudul Brand</label>
                <input class="input" name="isp_tagline" value="${esc(b.isp_tagline || '')}" oninput="Views.updateBrandingDraft('isp_tagline', this.value)">
              </div>
              <div class="form-group">
                <label class="form-label">Mode Tampilan Header Sidebar</label>
                <select class="input" name="app_logo_mode" onchange="Views.updateBrandingDraft('app_logo_mode', this.value)">
                  <option value="icon_and_text" ${(b.app_logo_mode || 'icon_and_text') === 'icon_and_text' ? 'selected' : ''}>Logo + Teks Nama Brand</option>
                  <option value="logo_only" ${b.app_logo_mode === 'logo_only' ? 'selected' : ''}>Hanya Logo Wordmark Penuh (Tanpa Teks)</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Latar Belakang Wadah Logo</label>
                <select class="input" name="app_logo_bg" onchange="Views.updateBrandingDraft('app_logo_bg', this.value)">
                  <option value="transparent" ${(b.app_logo_bg || 'transparent') === 'transparent' ? 'selected' : ''}>Transparan (Rekomendasi PNG/SVG)</option>
                  <option value="glass" ${b.app_logo_bg === 'glass' ? 'selected' : ''}>Glass Kaca Halus</option>
                  <option value="white" ${b.app_logo_bg === 'white' ? 'selected' : ''}>Putih Bersih (Untuk Logo Berwarna Gelap)</option>
                  <option value="dark" ${b.app_logo_bg === 'dark' ? 'selected' : ''}>Obsidian Gelap</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
                  <span>Tinggi Logo Aplikasi: <b id="lblAppLogoHeight" class="mono" style="color:var(--accent);">${esc(b.app_logo_height || '36')} px</b></span>
                  <span id="logoSaveHint" style="font-size:10.5px;color:#10b981;font-weight:700;"></span>
                </label>
                <div style="display:flex;align-items:center;gap:6px;">
                  <button type="button" class="btn btn-ghost btn-sm" title="Perkecil Logo Aplikasi (-2px)" onclick="Views.adjustLogoSize('app_logo_height', -2, 14, 120)" style="min-width:32px;padding:4px 8px;font-weight:800;">−</button>
                  <input type="range" name="app_logo_height" min="14" max="120" value="${esc(Math.max(14, Math.min(120, Number(b.app_logo_height || 36))))}" style="flex:1;" oninput="Views.updateBrandingDraft('app_logo_height', this.value)" onchange="Views.autoSaveBrandingStyle()">
                  <button type="button" class="btn btn-ghost btn-sm" title="Perbesar Logo Aplikasi (+2px)" onclick="Views.adjustLogoSize('app_logo_height', 2, 14, 120)" style="min-width:32px;padding:4px 8px;font-weight:800;">+</button>
                  <input id="numAppLogoHeight" type="number" class="input mono" min="14" max="120" value="${esc(Math.max(14, Math.min(120, Number(b.app_logo_height || 36))))}" style="width:64px;padding:4px 6px;font-size:11.5px;text-align:center;" oninput="Views.updateBrandingDraft('app_logo_height', this.value)" onchange="Views.setLogoPreset('app_logo_height', this.value, 14, 120)">
                </div>
                <div style="display:flex;gap:4px;margin-top:6px;flex-wrap:wrap;">
                  ${[['24','Kecil'],['36','Standar'],['52','Besar'],['72','XL']].map(([px, lbl]) => `<button type="button" class="btn btn-ghost btn-sm" style="padding:2px 7px;font-size:10px;height:22px;" onclick="Views.setLogoPreset('app_logo_height', ${px}, 14, 120)">${lbl} ${px}px</button>`).join('')}
                </div>
              </div>
              <div class="form-group">
                <label class="form-label">Radius Sudut Bingkai: <b id="lblAppLogoRadius" class="mono" style="color:var(--accent);">${esc(b.app_logo_radius ?? '10')} px</b></label>
                <input type="range" name="app_logo_radius" min="0" max="32" value="${esc(Math.min(32, Number(b.app_logo_radius ?? 10)))}" style="width:100%;" oninput="Views.updateBrandingDraft('app_logo_radius', this.value)">
              </div>
            </div>

            <div style="font-size:11.5px;font-weight:800;color:var(--gold);text-transform:uppercase;letter-spacing:0.08em;margin:14px 0 10px;padding-top:12px;border-top:1px solid var(--border);">B. Pilihan Template Invoice A4, Logo &amp; Dokumen Resmi</div>
            <input type="hidden" id="invTemplateInput" name="invoice_template" value="${esc(b.invoice_template || 'modern')}">
            <div style="margin-bottom:14px;">
              <label class="form-label" style="margin-bottom:8px;display:block;">Pilih Template Default Invoice A4 (5 Gaya Profesional)</label>
              <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;">
                ${[
                  ['modern', '✨ Modern Gradient', 'Aksen gradien modern & universal'],
                  ['corporate', '🏢 Corporate B2B', 'Kop banner, grid & kolom TTD resmi'],
                  ['minimal', '📄 Minimalist Swiss', 'Bersih, tajam & hemat tinta laser'],
                  ['executive', '👑 Executive Dark', 'Header obsidian & aksen emas mewah'],
                  ['compact', '📐 Compact A5', 'Ringkas hemat kertas setengah A4'],
                ].map(([tid, title, desc]) => {
                  const active = (b.invoice_template || 'modern') === tid;
                  return `
                    <button type="button" data-inv-tpl="${tid}" onclick="Views.updateBrandingDraft('invoice_template', '${tid}')" style="text-align:left;cursor:pointer;padding:10px 11px;border-radius:11px;border:1.5px solid ${active ? 'var(--accent)' : 'var(--border)'};background:${active ? 'rgba(56,189,248,0.12)' : 'var(--bg-elevated)'};color:var(--text-primary);transition:all .15s;">
                      <div style="font-weight:800;font-size:12px;margin-bottom:2px;">${title}</div>
                      <div class="text-muted" style="font-size:10.5px;line-height:1.35;">${desc}</div>
                    </button>
                  `;
                }).join('')}
              </div>
            </div>
            <input type="hidden" id="vcrTemplateInput" name="voucher_template" value="${esc(b.voucher_template || 'modern')}">
            <div style="margin-bottom:14px;">
              <label class="form-label" style="margin-bottom:8px;display:block;">Pilih Template Default Kartu Voucher WiFi (5 Gaya Cetak)</label>
              <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;">
                ${[
                  ['modern', '✨ Modern Card', 'Garis aksen brand, rapi & profesional'],
                  ['mikhmon', '🎨 Mikhmon Warna', 'Warna header otomatis sesuai harga'],
                  ['ticket', '🎟 Tiket Kupon', 'Model sobek dengan stub harga di kiri'],
                  ['neon', '⚡ Cyber Dark', 'Tema gelap neon untuk warkop & kafe'],
                  ['thermal_mini', '🖨 Hemat Tinta', 'Monokrom ringkas (muat 4–5 kolom/A4)'],
                ].map(([vid, title, desc]) => {
                  const active = (b.voucher_template || 'modern') === vid;
                  return `
                    <button type="button" data-vcr-tpl="${vid}" onclick="Views.updateBrandingDraft('voucher_template', '${vid}')" style="text-align:left;cursor:pointer;padding:10px 11px;border-radius:11px;border:1.5px solid ${active ? 'var(--accent)' : 'var(--border)'};background:${active ? 'rgba(56,189,248,0.12)' : 'var(--bg-elevated)'};color:var(--text-primary);transition:all .15s;">
                      <div style="font-weight:800;font-size:12px;margin-bottom:2px;">${title}</div>
                      <div class="text-muted" style="font-size:10.5px;line-height:1.35;">${desc}</div>
                    </button>
                  `;
                }).join('')}
              </div>
            </div>
            <div class="form-grid" style="margin-bottom:14px;">
              <div class="form-group">
                <label class="form-label">Posisi Logo Kop Invoice A4</label>
                <select class="input" name="invoice_logo_position" onchange="Views.updateBrandingDraft('invoice_logo_position', this.value)">
                  <option value="left" ${(b.invoice_logo_position || 'left') === 'left' ? 'selected' : ''}>Kiri — Logo sejajar Info Perusahaan</option>
                  <option value="top" ${b.invoice_logo_position === 'top' ? 'selected' : ''}>Atas — Logo di atas Info Perusahaan</option>
                  <option value="center" ${b.invoice_logo_position === 'center' ? 'selected' : ''}>Tengah — Kop Surat Resmi Rata Tengah</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
                  <span>Tinggi Logo Kop Cetak (Invoice, SPK, BAST, Struk): <b id="lblInvLogoHeight" class="mono" style="color:var(--gold);">${esc(b.invoice_logo_height || '56')} px</b></span>
                  <span id="invLogoSaveHint" style="font-size:10.5px;color:#10b981;font-weight:700;"></span>
                </label>
                <div style="display:flex;align-items:center;gap:6px;">
                  <button type="button" class="btn btn-ghost btn-sm" title="Perkecil Logo Kop (-4px)" onclick="Views.adjustLogoSize('invoice_logo_height', -4, 16, 180)" style="min-width:32px;padding:4px 8px;font-weight:800;">−</button>
                  <input type="range" name="invoice_logo_height" min="16" max="180" value="${esc(Math.max(16, Math.min(180, Number(b.invoice_logo_height || 56))))}" style="flex:1;" oninput="Views.updateBrandingDraft('invoice_logo_height', this.value)" onchange="Views.autoSaveBrandingStyle()">
                  <button type="button" class="btn btn-ghost btn-sm" title="Perbesar Logo Kop (+4px)" onclick="Views.adjustLogoSize('invoice_logo_height', 4, 16, 180)" style="min-width:32px;padding:4px 8px;font-weight:800;">+</button>
                  <input id="numInvLogoHeight" type="number" class="input mono" min="16" max="180" value="${esc(Math.max(16, Math.min(180, Number(b.invoice_logo_height || 56))))}" style="width:64px;padding:4px 6px;font-size:11.5px;text-align:center;" oninput="Views.updateBrandingDraft('invoice_logo_height', this.value)" onchange="Views.setLogoPreset('invoice_logo_height', this.value, 16, 180)">
                </div>
                <div style="display:flex;gap:4px;margin-top:6px;flex-wrap:wrap;">
                  ${[['36','Kecil'],['56','Standar'],['84','Besar'],['116','XL']].map(([px, lbl]) => `<button type="button" class="btn btn-ghost btn-sm" style="padding:2px 7px;font-size:10px;height:22px;" onclick="Views.setLogoPreset('invoice_logo_height', ${px}, 16, 180)">${lbl} ${px}px</button>`).join('')}
                </div>
              </div>
              <div class="form-group full">
                <label class="form-label">Warna Aksen Dokumen Invoice &amp; Slip</label>
                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                  <input id="invAccentPicker" type="color" name="invoice_accent_color" value="${esc(b.invoice_accent_color || '#0284c7')}" style="width:42px;height:34px;border:none;border-radius:8px;cursor:pointer;background:transparent;" oninput="Views.updateBrandingDraft('invoice_accent_color', this.value)">
                  ${swatches.map(c => `<button type="button" class="swatch-btn ${(b.invoice_accent_color || '#0284c7') === c ? 'active' : ''}" data-color="${c}" style="background:${c};" onclick="Views.updateBrandingDraft('invoice_accent_color', '${c}')"></button>`).join('')}
                </div>
              </div>
              <div class="form-group full" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:8px;background:var(--bg-elevated);padding:12px 14px;border-radius:12px;border:1px solid var(--border);">
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                  <input type="checkbox" name="invoice_logo_fallback_app" ${(b.invoice_logo_fallback_app ?? '1') === '1' ? 'checked' : ''} onchange="Views.updateBrandingDraft('invoice_logo_fallback_app', this.checked ? '1' : '0')">
                  Pakai Logo Aplikasi jika Logo Invoice kosong
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                  <input type="checkbox" name="invoice_show_name_with_logo" ${(b.invoice_show_name_with_logo ?? '1') === '1' ? 'checked' : ''} onchange="Views.updateBrandingDraft('invoice_show_name_with_logo', this.checked ? '1' : '0')">
                  Tampilkan teks Nama Brand di samping Logo
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                  <input type="checkbox" name="invoice_watermark_enabled" ${(b.invoice_watermark_enabled ?? '1') === '1' ? 'checked' : ''} onchange="Views.updateBrandingDraft('invoice_watermark_enabled', this.checked ? '1' : '0')">
                  Watermark Logo samar di latar dokumen A4
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                  <input type="checkbox" name="invoice_stamp_lunas" ${(b.invoice_stamp_lunas ?? '1') === '1' ? 'checked' : ''} onchange="Views.updateBrandingDraft('invoice_stamp_lunas', this.checked ? '1' : '0')">
                  Stempel "LUNAS" diagonal pada Invoice lunas
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                  <input type="checkbox" name="thermal_show_logo" ${(b.thermal_show_logo ?? '1') === '1' ? 'checked' : ''} onchange="Views.updateBrandingDraft('thermal_show_logo', this.checked ? '1' : '0')">
                  Tampilkan Logo monokrom di Struk Thermal 58mm
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
                  <input type="checkbox" name="voucher_show_logo" ${(b.voucher_show_logo ?? '1') === '1' ? 'checked' : ''} onchange="Views.updateBrandingDraft('voucher_show_logo', this.checked ? '1' : '0')">
                  Tampilkan Logo mini pada Kartu Voucher WiFi
                </label>
              </div>
              <div class="form-group full">
                <label class="form-label">Opasitas Watermark Logo A4: <b id="lblWmOpacity" class="mono">${esc(b.invoice_watermark_opacity || '6')}%</b></label>
                <input type="range" name="invoice_watermark_opacity" min="2" max="20" value="${esc(b.invoice_watermark_opacity || '6')}" style="width:100%;" oninput="Views.updateBrandingDraft('invoice_watermark_opacity', this.value)">
              </div>
              <div class="form-group full">
                <label class="form-label">Catatan Kaki (Footer) Invoice</label>
                <input class="input" name="invoice_footer" value="${esc(b.invoice_footer || '')}" oninput="Views.updateBrandingDraft('invoice_footer', this.value)">
              </div>
            </div>

            <div style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;">
              <div class="text-muted" style="font-size:12px;">Perubahan langsung aktif di Sidebar, Portal, Checkout &amp; PDF Cetak.</div>
              <button class="btn btn-primary" type="submit">💾 Simpan Pengaturan Logo &amp; Gaya</button>
            </div>
          </form>
        </div>

        <!-- LIVE INTERACTIVE PREVIEW PANEL -->
        <div class="card" style="position:sticky;top:16px;align-self:start;">
          <div class="card-header" style="flex-wrap:wrap;gap:8px;">
            <div>
              <h3 class="card-title">👁 Live Real-Time Preview</h3>
              <div class="card-subtitle">Pratinjau instan sebelum cetak</div>
            </div>
            <div style="display:flex;gap:6px;">
              <button type="button" class="btn ${_brandingPreviewTab === 'invoice' ? 'btn-primary' : 'btn-ghost'} btn-sm" data-bprev-tab="invoice" onclick="Views.setBrandingPreviewTab('invoice')">📄 Invoice A4</button>
              <button type="button" class="btn ${_brandingPreviewTab === 'voucher' ? 'btn-primary' : 'btn-ghost'} btn-sm" data-bprev-tab="voucher" onclick="Views.setBrandingPreviewTab('voucher')">🎫 Voucher</button>
              <button type="button" class="btn ${_brandingPreviewTab === 'thermal' ? 'btn-primary' : 'btn-ghost'} btn-sm" data-bprev-tab="thermal" onclick="Views.setBrandingPreviewTab('thermal')">🧾 58mm</button>
              <button type="button" class="btn ${_brandingPreviewTab === 'sidebar' ? 'btn-primary' : 'btn-ghost'} btn-sm" data-bprev-tab="sidebar" onclick="Views.setBrandingPreviewTab('sidebar')">🖥 App</button>
            </div>
          </div>
          <div id="brandingLivePreviewStage"></div>
        </div>
      </div>

      <!-- SMART SVG LOGO GENERATOR BUILT-IN -->
      <div class="card">
        <div class="card-header" style="flex-wrap:wrap;gap:12px;">
          <div>
            <h3 class="card-title">✨ Generator Logo Vektor SVG Instan (1-Klik Siap Pakai)</h3>
            <div class="card-subtitle">Belum punya file logo? Buat logo SVG vektor tajam (bebas pecah saat cetak A4) langsung di sini</div>
          </div>
          <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <input id="svgGenBrandName" class="input" style="width:170px;padding:7px 11px;" value="${esc(b.isp_name || 'VizBill')}" placeholder="Nama Brand ISP" oninput="Views.refreshSvgGeneratorPreviews()">
            <label style="display:flex;align-items:center;gap:5px;font-size:12px;">Warna 1 <input id="svgGenColor1" type="color" value="${_svgGenColor1}" style="width:30px;height:26px;border:none;background:transparent;cursor:pointer;" oninput="Views.refreshSvgGeneratorPreviews()"></label>
            <label style="display:flex;align-items:center;gap:5px;font-size:12px;">Warna 2 <input id="svgGenColor2" type="color" value="${_svgGenColor2}" style="width:30px;height:26px;border:none;background:transparent;cursor:pointer;" oninput="Views.refreshSvgGeneratorPreviews()"></label>
          </div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;">
          ${[
            ['cyber_fiber', 'Cyber Fiber Signal', 'Cocok untuk Logo Aplikasi & Favicon'],
            ['hex_shield', 'Hexagon NOC Shield', 'Gaya Enterprise Security & NOC'],
            ['corp_wordmark', 'Corporate Wordmark', 'Optimal untuk Kop Invoice A4 Putih'],
            ['circle_mono', 'Monogram Stamp', 'Elegan untuk Emblem & Watermark'],
          ].map(([id, title, desc]) => `
            <div class="svg-preset-card">
              <div id="svgPresetBox_${id}" class="alpha-checker ${id === 'corp_wordmark' ? 'light-bg' : ''}" style="width:100%;height:88px;min-height:88px;padding:10px;"></div>
              <div style="font-weight:700;font-size:13px;">${title}</div>
              <div class="text-muted" style="font-size:11px;">${desc}</div>
              <div style="display:flex;gap:6px;width:100%;margin-top:4px;">
                <button type="button" class="btn btn-primary btn-sm" style="flex:1;font-size:11px;padding:6px 8px;" onclick="Views.applyGeneratedSvg('${id}', 'app_logo')">→ Logo App</button>
                <button type="button" class="btn btn-ghost btn-sm" style="flex:1;font-size:11px;padding:6px 8px;" onclick="Views.applyGeneratedSvg('${id}', 'invoice_logo')">→ Logo Invoice</button>
              </div>
            </div>
          `).join('')}
        </div>
      </div>
    `;
  } else if (_settingsTab === 'general') {
    const canEdit = _settingsMeta.can_edit_settings !== false;
    tabHtml = `
      <div class="card">
        <div class="card-header">
          <div>
            <h3 class="card-title">Profil Perusahaan ISP, Rekening &amp; Pajak</h3>
            <div class="card-subtitle">PHP ${esc(sys.php_version)} • Engine Database: ${esc(sys.db_driver)}</div>
          </div>
          ${canEdit ? '' : '<span class="badge badge-muted">Hanya Baca (Admin / Superadmin)</span>'}
        </div>
        <form id="settingsForm">
          <div class="form-grid">
            <div class="form-group"><label class="form-label">Nama Brand ISP</label><input class="input" name="isp_name" value="${esc(st.isp_name || '')}" ${canEdit ? '' : 'readonly'}></div>
            <div class="form-group"><label class="form-label">Nama Badan Hukum (PT/CV)</label><input class="input" name="isp_legal_name" value="${esc(st.isp_legal_name || '')}" ${canEdit ? '' : 'readonly'}></div>
            <div class="form-group"><label class="form-label">NPWP</label><input class="input mono" name="isp_npwp" value="${esc(st.isp_npwp || '')}" ${canEdit ? '' : 'readonly'}></div>
            <div class="form-group"><label class="form-label">Telepon NOC / Billing</label><input class="input mono" name="isp_phone" value="${esc(st.isp_phone || '')}" ${canEdit ? '' : 'readonly'}></div>
            <div class="form-group full"><label class="form-label">Alamat Kantor Pusat</label><input class="input" name="isp_address" value="${esc(st.isp_address || '')}" ${canEdit ? '' : 'readonly'}></div>
            <div class="form-group"><label class="form-label">Rekening Bank Utama</label><input class="input" name="bank_primary" value="${esc(st.bank_primary || '')}" ${canEdit ? '' : 'readonly'}></div>
            <div class="form-group">
              <label class="form-label">Tarif PPN Default (%)</label>
              <input class="input" type="number" min="0" max="100" step="0.5" name="ppn_rate" value="${esc(st.ppn_rate || '11')}" ${canEdit ? '' : 'readonly'}>
              <div class="text-muted" style="font-size:11px;margin-top:4px;">Digunakan pada invoice &amp; checkout; aturan jatuh tempo/isolir dikelola di menu Siklus Invoice.</div>
            </div>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:8px;">
            ${canEdit ? '<button class="btn btn-primary" type="submit">💾 Simpan Profil Perusahaan</button>' : ''}
            <button class="btn btn-ghost" type="button" onclick="App.navigate('billing_cycle')">⚙ Siklus Invoice &amp; Isolir →</button>
            <button class="btn btn-ghost" type="button" onclick="App.navigate('gateway')">💳 Payment Gateway →</button>
          </div>
        </form>
      </div>

      <div class="card" style="margin-top:16px;">
        <div class="card-header">
          <div>
            <h3 class="card-title">📱 Konfigurasi WhatsApp Gateway Real (Fonnte / Wablas / Custom API)</h3>
            <div class="card-subtitle">Kirim tagihan, bukti lunas &amp; notifikasi isolir langsung melalui API provider WhatsApp asli (tanpa mode demo).</div>
          </div>
          ${String(st.wa_gateway_token || '').trim() && !String(st.wa_gateway_token || '').toUpperCase().startsWith('DEMO-')
            ? '<span class="badge badge-success">● Token Live Terpasang</span>'
            : '<span class="badge badge-warning">⚠ Belum / Token Demo</span>'}
        </div>
        <form id="waSettingsForm">
          <div class="form-grid">
            <div class="form-group">
              <label class="form-label">Provider WhatsApp</label>
              <select class="input" name="wa_gateway_provider" ${canEdit ? '' : 'disabled'}>
                <option value="Fonnte Cloud" ${(st.wa_gateway_provider || '').toLowerCase().includes('fonnte') ? 'selected' : ''}>Fonnte Cloud (api.fonnte.com)</option>
                <option value="Wablas Cloud" ${(st.wa_gateway_provider || '').toLowerCase().includes('wablas') ? 'selected' : ''}>Wablas Cloud API</option>
                <option value="Custom Webhook" ${(st.wa_gateway_provider || '').toLowerCase().includes('custom') ? 'selected' : ''}>Custom WA Gateway HTTP POST</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Endpoint URL API WhatsApp *</label>
              <input class="input mono" name="wa_gateway_url" value="${esc(st.wa_gateway_url || 'https://api.fonnte.com/send')}" placeholder="https://api.fonnte.com/send" ${canEdit ? '' : 'readonly'}>
            </div>
            <div class="form-group full">
              <label class="form-label">API Token / Device Key Provider *</label>
              <div style="display:flex;gap:8px;align-items:center;">
                <input id="waTokenInp" type="password" class="input mono" name="wa_gateway_token" value="${esc(st.wa_gateway_token || '')}" placeholder="Tempel API Token asli dari dashboard provider" ${canEdit ? '' : 'readonly'} style="flex:1;">
                <button type="button" class="btn btn-ghost btn-sm" onclick="const w=document.getElementById('waTokenInp');if(w)w.type=w.type==='password'?'text':'password';">👁</button>
              </div>
            </div>
          </div>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-top:8px;">
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
              ${canEdit ? '<button class="btn btn-primary" type="submit">💾 Simpan Konfigurasi WA</button>' : ''}
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
              <input id="waTestPhoneInp" class="input mono" style="width:170px;padding:7px 10px;font-size:12px;" placeholder="0812xxxx (Nomor Tes)">
              <button type="button" class="btn btn-emerald btn-sm" id="btnTestWaReal">📲 Tes Kirim WA Real</button>
            </div>
          </div>
        </form>
      </div>
    `;
  } else {
    const canManageStaff = _settingsMeta.can_edit_settings !== false;
    const myId = Number(state.user?.id || 0);
    const isGlobalSuper = Boolean(_settingsMeta.can_create_superadmin);
    const rolesMatrix = _settingsMeta.roles_matrix || {};
    const moduleCatalog = _settingsMeta.module_catalog || {};
    const roleKeys = Object.keys(rolesMatrix);
    const modEntries = Object.entries(moduleCatalog);
    const countByRole = {};
    users.forEach(u => {
      const r = String(u.role || '').toLowerCase();
      countByRole[r] = (countByRole[r] || 0) + 1;
    });

    const rbacCard = roleKeys.length ? `
      <div class="card" style="margin-bottom:18px;">
        <div class="card-header" style="flex-wrap:wrap;gap:10px;">
          <div>
            <h3 class="card-title">🛡️ Role Akses Default &amp; Matriks Izin Modul (RBAC)</h3>
            <div class="card-subtitle">Atur modul mana yang dapat diakses setiap role staff secara otomatis di menu sidebar &amp; API backend.</div>
          </div>
          ${canManageStaff ? `
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <button type="button" class="btn btn-ghost btn-sm" id="btnRbacResetDefault">↺ Reset ke Default</button>
              <button type="button" class="btn btn-primary btn-sm" id="btnRbacSaveMatrix">💾 Simpan Matriks Role</button>
            </div>
          ` : '<span class="badge badge-muted">Hanya Admin / Superadmin</span>'}
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px;margin-bottom:16px;">
          ${roleKeys.map(rk => {
            const meta = rolesMatrix[rk] || {};
            const cnt = countByRole[rk] || 0;
            const mods = Array.isArray(meta.modules) ? meta.modules : [];
            return `
              <div style="padding:11px 13px;border-radius:12px;border:1px solid var(--border);background:var(--bg-elevated);display:flex;flex-direction:column;justify-content:space-between;gap:6px;">
                <div>
                  <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;">
                    <span class="badge badge-${esc(meta.badge || 'info')}">${esc(meta.label || rk.toUpperCase())}</span>
                    <span class="mono text-muted" style="font-size:11px;">${cnt} akun • ${mods.length}/${modEntries.length} modul</span>
                  </div>
                  <div style="font-size:11.5px;color:var(--text-secondary);margin-top:6px;line-height:1.45;">${esc(meta.desc || '')}</div>
                </div>
                <div style="font-size:10.5px;color:var(--text-muted);" class="mono">${meta.locked ? '🔒 Terkunci Full Akses' : (meta.is_custom ? '✦ Disesuaikan Admin' : '✓ Preset Default')}</div>
              </div>
            `;
          }).join('')}
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Role Akses</th>
                ${modEntries.map(([mk, ml]) => {
                  const isMoneyCap = mk === 'money';
                  const thTitle = isMoneyCap ? 'Kontrol tampilkan/sembunyikan nominal uang (Rp) di semua modul' : ml;
                  const sub = isMoneyCap ? 'Nominal Rp' : ml.split('/')[0].split(',')[0].trim();
                  return `<th class="text-center" style="font-size:10.5px;min-width:86px;${isMoneyCap ? 'background:rgba(245,158,11,0.08);color:#b45309;' : ''}" title="${esc(thTitle)}">${isMoneyCap ? '💰 UANG (RP)' : esc(mk.toUpperCase())}<div class="text-muted" style="font-weight:500;font-size:9.5px;line-height:1.2;">${esc(sub)}</div></th>`;
                }).join('')}
              </tr>
            </thead>
            <tbody>
              ${roleKeys.map(rk => {
                const meta = rolesMatrix[rk] || {};
                const mods = Array.isArray(meta.modules) ? meta.modules : [];
                const rowLocked = Boolean(meta.locked) || !canManageStaff;
                return `
                  <tr>
                    <td style="white-space:nowrap;">
                      <b style="font-size:12.5px;">${esc(meta.label || rk)}</b>
                      <div class="mono text-muted" style="font-size:10px;">${esc(rk)}</div>
                    </td>
                    ${modEntries.map(([mk]) => {
                      const checked = mods.includes(mk) || Boolean(meta.locked);
                      const dis = rowLocked || mk === 'dashboard';
                      return `<td class="text-center"><input type="checkbox" class="rbac-chk" data-role="${esc(rk)}" data-mod="${esc(mk)}" ${checked ? 'checked' : ''} ${dis ? 'disabled' : ''} style="width:16px;height:16px;cursor:${dis ? 'not-allowed' : 'pointer'};accent-color:var(--accent);"></td>`;
                    }).join('')}
                  </tr>
                `;
              }).join('')}
            </tbody>
          </table>
        </div>
      </div>
    ` : '';

    tabHtml = `
      ${rbacCard}
      <div class="grid-12">
        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Security &amp; Activity Audit Log</h3>
            <span class="badge badge-info mono">${audits.length} Log Terbaru</span>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Waktu</th><th>Aktor</th><th>Aksi</th><th>Detail Aktivitas</th><th>IP</th></tr></thead>
              <tbody>
                ${audits.map(a => `
                  <tr>
                    <td class="mono text-muted" style="font-size:11.5px;white-space:nowrap;">${esc(a.created_at)}</td>
                    <td style="font-weight:600;">${esc(a.actor_name)}</td>
                    <td><span class="badge badge-purple mono">${esc(a.action)}</span></td>
                    <td style="font-size:12.5px;">${esc(a.details)}</td>
                    <td class="mono text-muted" style="font-size:11.5px;">${esc(a.ip_address)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Akun Login Staff &amp; Role</h3>
            ${canManageStaff ? `<button class="btn btn-primary btn-sm" onclick="Views.openUserModal()">+ Buat Akun Login</button>` : ''}
          </div>
          ${users.map(u => {
            const active = Number(u.is_active ?? 1) === 1;
            const canToggle = canManageStaff && Number(u.id) !== myId && (u.role !== 'superadmin' || isGlobalSuper);
            const rMeta = rolesMatrix[String(u.role || '').toLowerCase()] || {};
            const rBadge = rMeta.badge || 'info';
            const rLabel = rMeta.label || String(u.role || 'staff').toUpperCase();
            return `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px 12px;border:1px solid var(--border);border-radius:12px;margin-bottom:8px;${active ? '' : 'opacity:0.62;'}">
              <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                <div style="width:34px;height:34px;flex-shrink:0;border-radius:9px;background:${esc(u.avatar_color || '#00d4ff')};color:#03111f;font-weight:800;display:flex;align-items:center;justify-content:center;">${esc((u.full_name || 'U')[0])}</div>
                <div style="min-width:0;">
                  <div style="font-weight:700;font-size:13px;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <span>${esc(u.full_name)}</span>
                    ${active ? '' : '<span class="badge badge-danger" style="font-size:9.5px;padding:1px 6px;">NONAKTIF</span>'}
                    ${u.employee_id ? `<span class="badge badge-success" style="font-size:9.5px;padding:1px 6px;" title="Tersinkron ke menu Gaji, Insentif & BPJS">💼 ${esc(u.employee_code || 'Payroll')}</span>` : '<span class="badge badge-muted" style="font-size:9.5px;padding:1px 6px;">Login Saja</span>'}
                  </div>
                  <div class="mono text-muted" style="font-size:11px;">@${esc(u.username)} • ${esc(u.pop_code ? '🔒 ' + u.pop_code : '🌐 Semua POP')}</div>
                </div>
              </div>
              <div style="display:flex;align-items:center;gap:6px;flex-shrink:0;flex-wrap:wrap;justify-content:flex-end;">
                <span class="badge badge-${esc(rBadge)}">${esc(rLabel)}</span>
                ${canToggle ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:3px 8px;font-size:10.5px;" onclick="Views.openUserRoleModal(${u.id})">✏️ Role</button>` : ''}
                ${canToggle ? `<button type="button" class="btn ${active ? 'btn-ghost' : 'btn-emerald'} btn-sm" style="padding:3px 8px;font-size:10.5px;" onclick="Views.toggleUserActive(${u.id}, '${escJs(u.username)}', ${active ? 0 : 1})">${active ? 'Nonaktifkan' : 'Aktifkan'}</button>` : ''}
              </div>
            </div>
          `; }).join('')}
        </div>
      </div>
    `;
  }

  el.innerHTML = `
    <div style="display:flex;gap:8px;margin-bottom:18px;flex-wrap:wrap;align-items:center;justify-content:space-between;">
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        ${tabBtn('branding', '🎨 Logo Aplikasi & Invoice')}
        ${tabBtn('general', '🏢 Profil Perusahaan & Pajak')}
        ${tabBtn('staff', `👥 Staff (${users.length}) & Audit Log`)}
      </div>
      <div class="mono text-muted" style="font-size:11.5px;">PHP ${esc(sys.php_version)} • ${esc(sys.db_driver)}</div>
    </div>
    ${tabHtml}
  `;

  if (_settingsTab === 'branding') {
    bindLogoDropzone('dropAppLogo', 'fileAppLogo', 'app_logo');
    bindLogoDropzone('dropInvoiceLogo', 'fileInvoiceLogo', 'invoice_logo');
    bindLogoDropzone('dropFavicon', 'fileFavicon', 'app_favicon');
    const bForm = document.getElementById('brandingStyleForm');
    if (bForm) bForm.addEventListener('submit', saveBrandingForm);
    renderLiveBrandingPreview();
    refreshSvgGeneratorPreviews();
  }

  const sForm = document.getElementById('settingsForm');
  if (sForm) {
    sForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await api('settings_save', { method: 'POST', body: { settings: body } });
        if (body.isp_name) App.applyBranding({ isp_name: body.isp_name });
        toast(res.message, 'success');
      } catch (err) { toast(err.message, 'error'); }
    });
  }

  const waForm = document.getElementById('waSettingsForm');
  if (waForm) {
    waForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await api('settings_save', { method: 'POST', body: { settings: body } });
        toast(res.message, 'success');
        navigate('settings');
      } catch (err) { toast(err.message, 'error'); }
    });
    document.getElementById('btnTestWaReal')?.addEventListener('click', async () => {
      const phone = (document.getElementById('waTestPhoneInp')?.value || '').trim();
      if (!phone) { toast('Masukkan nomor WhatsApp tujuan tes terlebih dahulu.', 'error'); return; }
      try {
        const res = await api('whatsapp_send', {
          method: 'POST',
          body: { phone, recipient_name: 'Admin Test', message: `Tes koneksi WhatsApp Gateway real dari ${st.isp_name || 'EXRadius'} berhasil.` },
        });
        toast(res.message || 'Pesan WhatsApp terkirim.', 'success');
      } catch (err) { toast(err.message, 'error'); }
    });
  }

  document.getElementById('btnRbacSaveMatrix')?.addEventListener('click', async () => {
    const matrix = {};
    el.querySelectorAll('.rbac-chk').forEach(chk => {
      const r = chk.getAttribute('data-role');
      const m = chk.getAttribute('data-mod');
      if (!r || !m || r === 'superadmin') return;
      matrix[r] ||= [];
      if (chk.checked) matrix[r].push(m);
    });
    try {
      const res = await api('roles_matrix_save', { method: 'POST', body: { matrix } });
      toast(res.message, 'success');
      if (typeof window.App?.refreshRolePermissions === 'function') {
        await window.App.refreshRolePermissions();
      }
      _settingsTab = 'staff';
      navigate('settings');
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('btnRbacResetDefault')?.addEventListener('click', async () => {
    if (!confirm('Reset seluruh izin role akses ke konfigurasi default?')) return;
    try {
      const res = await api('roles_matrix_save', { method: 'POST', body: { reset_default: true } });
      toast(res.message, 'info');
      if (typeof window.App?.refreshRolePermissions === 'function') {
        await window.App.refreshRolePermissions();
      }
      _settingsTab = 'staff';
      navigate('settings');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openUserModal() {
  const canSuper = Boolean(_settingsMeta.can_create_superadmin);
  const unlinkedEmps = _settingsMeta.unlinked_employees || [];
  const myPopId = state.user?.pop_id ? Number(state.user.pop_id) : 0;
  const isBranchLocked = Boolean(myPopId && (state.user?.role || '') !== 'superadmin');
  const pops = state.cache.pops || [];

  const rolesMatrix = _settingsMeta.roles_matrix || {};
  const roleKeys = Object.keys(rolesMatrix).length
    ? Object.keys(rolesMatrix).filter(r => r !== 'superadmin' || canSuper)
    : ['admin', 'noc', 'finance', 'collector', 'sales', 'technician', 'cs', 'koordinator'].concat(canSuper ? ['superadmin'] : []);
  const roleFallbackLabels = {
    admin: 'Admin Billing', noc: 'NOC Engineer', finance: 'Finance / Kasir',
    collector: 'Collector / Penagih', sales: 'Sales / Marketing',
    technician: 'Teknisi Lapangan', cs: 'Customer Service', koordinator: 'Koordinator Wilayah', superadmin: 'Superadmin',
  };
  const roleOptionsHtml = roleKeys.map(r => `<option value="${esc(r)}">${esc(rolesMatrix[r]?.label || roleFallbackLabels[r] || r.toUpperCase())}</option>`).join('');

  openModal('Buat Akun Login Staff Baru', `
    <form id="userForm">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Nama Lengkap *</label><input class="input" name="full_name" id="usrFullNameInp" required></div>
        <div class="form-group"><label class="form-label">Username *</label><input class="input mono" name="username" required></div>
        <div class="form-group"><label class="form-label">Email *</label><input class="input" type="email" name="email" id="usrEmailInp" required></div>
        <div class="form-group"><label class="form-label">Password *</label><input class="input" type="password" name="password" required minlength="6"></div>
        <div class="form-group"><label class="form-label">Role Akses</label>
          <select class="input" name="role" id="usrRoleSel">
            ${roleOptionsHtml}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Cakupan POP / Cabang</label>
          <select class="input" name="pop_id" id="usrPopSel" ${isBranchLocked ? 'disabled' : ''}>
            ${isBranchLocked ? '' : '<option value="">🌐 Semua POP (Akses Pusat)</option>'}
            ${pops.map(p => `<option value="${p.id}" ${isBranchLocked && Number(p.id) === myPopId ? 'selected' : ''}>🔒 Khusus ${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">No HP / WA</label><input class="input" name="phone" id="usrPhoneInp"></div>
        <div class="form-group full" style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;flex-wrap:wrap;">
            <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;color:#4f46e5;">💼 Integrasi Daftar Gaji (Payroll)</div>
            <select id="usrPayrollModeSel" name="payroll_sync_mode" class="input input-sm" style="width:auto;min-width:240px;">
              <option value="new">Sekaligus Daftarkan ke Daftar Gaji</option>
              ${unlinkedEmps.length ? `<option value="link">Tautkan ke Karyawan yang Ada (${unlinkedEmps.length})</option>` : ''}
              <option value="none">Hanya Akun Login (Tanpa Daftar Gaji)</option>
            </select>
          </div>
          <div id="usrPayNewBox" style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
            <div><label class="form-label" style="font-size:11px;">Jabatan di Payroll (Opsional)</label><input class="input input-sm" name="position" placeholder="Otomatis mengikuti Role"></div>
            <div><label class="form-label" style="font-size:11px;">Gaji Pokok Awal (Rp)</label><input class="input input-sm mono" type="number" min="0" step="50000" name="base_salary" value="0"></div>
          </div>
          ${unlinkedEmps.length ? `
            <div id="usrPayLinkBox" style="display:none;">
              <label class="form-label" style="font-size:11px;">Pilih Karyawan di Daftar Gaji</label>
              <select class="input input-sm" name="link_employee_id" id="usrLinkEmpSel">
                <option value="">— Pilih Karyawan —</option>
                ${unlinkedEmps.map(e => `<option value="${e.id}" data-name="${esc(e.full_name)}" data-phone="${esc(e.phone || '')}" data-email="${esc(e.email || '')}" data-pop="${e.pop_id || ''}">${esc(e.employee_code)} — ${esc(e.full_name)} (${esc(e.position)})</option>`).join('')}
              </select>
            </div>` : ''}
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Buat Akun Staff</button>
      </div>
    </form>
  `, 560);

  const pModeSel = document.getElementById('usrPayrollModeSel');
  const linkEmpSel = document.getElementById('usrLinkEmpSel');
  if (pModeSel) {
    const togglePayBox = () => {
      const m = pModeSel.value;
      const nb = document.getElementById('usrPayNewBox');
      const lb = document.getElementById('usrPayLinkBox');
      if (nb) nb.style.display = m === 'new' ? 'grid' : 'none';
      if (lb) lb.style.display = m === 'link' ? 'block' : 'none';
    };
    pModeSel.addEventListener('change', togglePayBox);
    togglePayBox();
  }
  if (linkEmpSel) {
    linkEmpSel.addEventListener('change', () => {
      const opt = linkEmpSel.options[linkEmpSel.selectedIndex];
      if (!opt || !opt.value) return;
      const fn = document.getElementById('usrFullNameInp');
      const ph = document.getElementById('usrPhoneInp');
      const em = document.getElementById('usrEmailInp');
      if (fn && !fn.value.trim()) fn.value = opt.getAttribute('data-name') || '';
      if (ph && !ph.value.trim()) ph.value = opt.getAttribute('data-phone') || '';
      if (em && !em.value.trim() && opt.getAttribute('data-email')) em.value = opt.getAttribute('data-email') || '';
    });
  }

  document.getElementById('userForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const payload = Object.fromEntries(new FormData(e.target).entries());
      if (isBranchLocked && myPopId) payload.pop_id = String(myPopId);
      if (payload.payroll_sync_mode === 'new') {
        payload.sync_payroll = 1;
        delete payload.link_employee_id;
      } else if (payload.payroll_sync_mode === 'link') {
        delete payload.sync_payroll;
      } else {
        delete payload.sync_payroll;
        delete payload.link_employee_id;
      }
      const res = await api('user_create', { method: 'POST', body: payload });
      closeModal();
      toast(res.message, 'success');
      _settingsTab = 'staff';
      navigate('settings');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function toggleUserActive(id, username, nextActive) {
  const actTxt = nextActive ? 'aktifkan kembali' : 'nonaktifkan';
  if (!confirm(`Yakin ingin ${actTxt} akun staff @${username}?`)) return;
  try {
    const res = await api('user_toggle_active', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    _settingsTab = 'staff';
    navigate('settings');
  } catch (err) { toast(err.message, 'error'); }
}

function openUserRoleModal(id) {
  const u = (_settingsMeta.users || []).find(x => Number(x.id) === Number(id));
  if (!u) return;
  const canSuper = Boolean(_settingsMeta.can_create_superadmin);
  const myPopId = state.user?.pop_id ? Number(state.user.pop_id) : 0;
  const isBranchLocked = Boolean(myPopId && (state.user?.role || '') !== 'superadmin');
  const pops = state.cache.pops || [];
  const rolesMatrix = _settingsMeta.roles_matrix || {};
  const roleOptions = Object.keys(rolesMatrix).length
    ? Object.keys(rolesMatrix).filter(r => r !== 'superadmin' || canSuper).map(r => `<option value="${esc(r)}" ${u.role === r ? 'selected' : ''}>${esc(rolesMatrix[r].label || r)}</option>`).join('')
    : ['admin', 'noc', 'finance', 'collector', 'sales', 'technician', 'cs', 'koordinator'].concat(canSuper ? ['superadmin'] : []).map(r => `<option value="${r}" ${u.role === r ? 'selected' : ''}>${r.toUpperCase()}</option>`).join('');

  openModal(`Ubah Role & POP — @${esc(u.username)}`, `
    <form id="userRoleEditForm">
      <input type="hidden" name="id" value="${u.id}">
      <div class="form-grid">
        <div class="form-group full">
          <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12.5px;">
            <b>${esc(u.full_name)}</b> <span class="mono text-muted">(@${esc(u.username)})</span>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Role Akses Default</label>
          <select class="input" name="role">${roleOptions}</select>
        </div>
        <div class="form-group">
          <label class="form-label">Cakupan POP / Cabang</label>
          <select class="input" name="pop_id" ${isBranchLocked ? 'disabled' : ''}>
            ${isBranchLocked ? '' : `<option value="" ${!u.pop_id ? 'selected' : ''}>🌐 Semua POP (Akses Pusat)</option>`}
            ${pops.map(p => `<option value="${p.id}" ${Number(u.pop_id || 0) === Number(p.id) ? 'selected' : ''}>🔒 Khusus ${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Perubahan Role</button>
      </div>
    </form>
  `, 480);

  document.getElementById('userRoleEditForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const payload = Object.fromEntries(new FormData(e.target).entries());
      if (isBranchLocked && myPopId) payload.pop_id = String(myPopId);
      const res = await api('user_update_role', { method: 'POST', body: payload });
      closeModal();
      toast(res.message, 'success');
      _settingsTab = 'staff';
      navigate('settings');
    } catch (err) { toast(err.message, 'error'); }
  });
}


export const exportsMap = {
  settings,
  openUserModal,
  openUserRoleModal,
  toggleUserActive,
  switchSettingsTab,
  setBrandingPreviewTab,
  updateBrandingDraft,
  adjustLogoSize,
  setLogoPreset,
  autoSaveBrandingStyle,
  resetBrandingSlot,
  copyAppLogoToInvoice,
  refreshSvgGeneratorPreviews,
  applyGeneratedSvg,
};
