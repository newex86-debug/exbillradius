/**
 * NexaBill ISP Pro — Core SPA Engine, API Client, Modals, Drawers & Live Telemetry
 */

window.App = (() => {
  const state = {
    user: null,
    route: 'dashboard',
    ispName: 'VizBill',
    branding: {},
    dbDriver: 'SQLITE',
    selectedPopId: '',
    telemetryPopKey: '__init__',
    nocBaseRx: 0,
    nocBaseTx: 0,
    nocHasSim: true,
    rxSeries: [1840, 1920, 2050, 1980, 2190, 2240, 2110, 2280, 2340, 2260, 2390, 2410],
    txSeries: [620, 650, 710, 680, 740, 790, 730, 810, 845, 805, 860, 880],
    cache: {
      pops: [],
      packages: [],
      routers: [],
      odps: [],
      areas: [],
      ontModels: [],
      ontStockReady: [],
    },
    telemetryTimer: null,
    lastBookingRoute: 'bookings_all',
  };

  const ROUTE_META = {
    dashboard:    ['Executive Command Center', 'Ringkasan Bisnis ISP, Billing & Kesehatan Jaringan Real-Time'],
    voucher_hub:   ['Hotspot & Voucher Terpadu', 'Generator Batch Voucher, Monitor Online/Offline Real-Time, & Penjualan POS Kantor/Reseller'],
    mitra_hub:     ['Mitra Reseller, Master Biller & Isi Saldo', 'Pendaftaran Reseller Voucher/Biller, Master Tarif & POS Loket Biller, serta Riwayat Isi Saldo'],
    reseller_billing_hub: ['Penagihan, Pelunasan & Keuangan Mitra', 'Penagihan Kasbon & Konsinyasi, Validasi Setoran Kolektor & Analisis Profitabilitas Voucher'],
    master_hub:   ['Master Data & Paket Layanan', 'Wilayah/Area, Tipe ONT/CPE, Stok ONT Cabutan & Katalog Paket Internet'],
    system_hub:   ['Sistem & SaaS', 'Pengaturan Aplikasi, Branding, Audit Log & Manajemen Sewa SaaS'],
    pops:         ['Manajemen Multi-POP & Cabang', 'Perbandingan Omzet, Laba Rugi, Bandwidth, Pelanggan & ODP Antar-POP'],
    master_data:  ['Hub Master Data Referensi', 'Pusat manajemen Wilayah/Area, Tipe ONT/CPE, POP, Paket, Karyawan, Perangkat & Hak Akses'],
    customers:      ['Manajemen Pelanggan & CRM', 'Database Pelanggan FTTH/Hotspot/Dedicated & Pelanggan Gratis, Kredensial, Redaman & Kontrol Layanan'],
    customer_monitor: ['Monitor Pelanggan Online & Offline', 'Pemantauan Sesi Aktif PPPoE, Hotspot/Member & Bonus Hotspot, Kick CoA PoD, Isolir, Cuti, Reset MAC & Edit Speed Live'],
    bookings:           ['Booking, Instalasi & Aktivasi (PSB Pipeline)', 'Alur Terpadu Booking Masuk, Survey & Reservasi Port ODP, Instalasi Lapangan, QA Optik & Aktivasi 1-Klik'],
    bookings_all:       ['Booking & Instalasi PSB — Semua Antrean', 'Kanban Pipeline 5 Tahap & Manajemen Antrean Pasang Baru'],
    bookings_booked:    ['PSB • 1. Booking Masuk', 'Verifikasi Permintaan Pasang Baru & Penjadwalan Teknisi'],
    bookings_scheduled: ['PSB • 2. Terjadwal Survey & ODP', 'Penugasan Teknisi Lapangan, Cetak SPK & Reservasi Port ODP'],
    bookings_installing:['PSB • 3. Proses Instalasi Lapangan', 'Pemantauan Teknisi On-Site, Penarikan Dropcore & Input QA Optik'],
    bookings_ready:     ['PSB • 4. Aktivasi & Aktif', 'Aktivasi 1-Klik, Kredensial EXRadius, BAST & Pelanggan Teraktivasi'],
    bookings_activated: ['PSB • 4. Aktivasi & Aktif', 'Aktivasi 1-Klik, Kredensial EXRadius, BAST & Pelanggan Teraktivasi'],
    bookings_cancelled: ['PSB • Booking Dibatalkan', 'Riwayat Pembatalan & Pemulihan Antrean Booking'],
    free_customers: ['Pelanggan Gratis (Bebas Invoice)', 'Manajemen Akun Gratis, Barter Lahan/ODP, Karyawan, CSR & VIP — Bebas Tagihan & Bebas Isolir'],
    packages:      ['Paket Internet & Layanan', 'Konfigurasi Kecepatan Bandwidth, Burst Limit & Mapping Profile MikroTik'],
    customer_billing: ['Terima Setoran', 'Menu untuk Penagih menerima pembayaran & mencatat setoran tagihan pelanggan'],
    customer_settlements: ['Validasi Setoran', 'Verifikasi penerimaan setoran penagih & konfirmasi transfer pelanggan'],
    invoices:      ['Billing, Tagihan & Auto-Isolir', 'Generate Tagihan Bulanan, Pembayaran QRIS/VA, Struk Thermal & Auto-Isolir'],
    billing_cycle: ['Pengaturan Invoice & Siklus Penagihan', 'Siklus Penagihan Default, Prorata Tagihan Pertama, Timeline Terbit & Jadwal Isolir (WIB)'],
    gateway:       ['Payment Gateway Hub (Tripay, Midtrans, Xendit, Duitku)', 'QRIS Dinamis, Virtual Account Otomatis, Biaya Admin Channel & Live Webhook Callback'],
    reseller_partners:    ['Pendaftaran & Manajemen Mitra', 'Registrasi Reseller Voucher, Reseller + Biller, dan Loket Biller dengan Skema Komisi, Limit & PIN Portal'],
    biller_master:        ['Master Biller & POS Loket Pembayaran', 'Konfigurasi Fee Biller per Mitra & Paket, POS Loket Tagihan Pelanggan (Auto-Unisolir) & Riwayat Resi'],
    reseller_topups:      ['Riwayat Isi Saldo Mitra', 'Riwayat Top-Up Deposit, Persetujuan Pengajuan Top-Up Portal, Koreksi Saldo & Integrasi Buku Kas Global'],
    reseller_billing:     ['Penagihan Reseller', 'Menu untuk Penagih menerima pembayaran kasbon & konsinyasi deposit voucher reseller'],
    reseller_settlements: ['Pelunasan Reseller', 'Verifikasi penerimaan setoran Kasbon & Konsinyasi dari Reseller'],
    finance:      ['Keuangan & Buku Kas Global', 'Saldo Multi-Akun Kas & Bank, Mutasi Keluar-Masuk, Transfer Internal & Laporan Laba Rugi'],
    global_cashbook: ['Keuangan & Buku Kas Global', 'Saldo Multi-Akun Kas & Bank, Mutasi Keluar-Masuk, Transfer Internal & Laporan Laba Rugi'],
    tax_report:   ['Laporan PPN, BHP & USO ISP', 'Rekonsiliasi PPN Keluaran/Masukan, Perhitungan BHP Telekomunikasi 0,5% & Kontribusi USO 1,25% Komdigi'],
    payroll:              ['Gaji, Insentif & BPJS', 'Manajemen Gaji Pokok, BPJS Ketenagakerjaan & Kesehatan, Bonus/Kasbon, Slip Gaji & Pencairan'],
    incentives:           ['Insentif & Potongan', 'Daftar Semua Bonus, Insentif Otomatis/Manual & Potongan Karyawan + Pencairan ke Buku Kas'],
    incentive_categories: ['Master Insentif & Potongan', 'Kelola Pos Kategori Insentif Pendapatan Tambahan & Potongan Gaji Karyawan'],
    payroll_settings:     ['Pengaturan Gaji & Auto Transfer', 'Preferensi Siklus Cutoff Gaji, Memo Slip, Kebijakan Roster & Integrasi Flip / Xendit / Duitku'],
    radius:       ['Mikrotik (NAS EXRadius)', 'Generator Script RouterOS v6/v7 & Multi-WAN 2+ ISP, Manajemen Klien NAS & OpenVPN Tunnel'],
    routers:      ['Data Router MikroTik', 'Inventaris Router, Coverage Area, Port API/Winbox, PIC & Backup Auto-Failover'],
    radius_online:['Pengguna Online (EXRadius)', 'Monitor Sesi Aktif PPPoE/Hotspot via EXRadius RadAcct, Trafik & CoA Disconnect'],
    radius_logs:  ['Log Autentikasi (RADIUS)', 'Riwayat Login Access-Accept & Access-Reject Real-Time, Diagnosa & Export CSV'],
    olt_remote:   ['Remote OLT Multi-Brand', 'Kelola Hioso, Hisfocus, VSOL, HSGQ, ZTE, C-Data & Global via VPN MikroTik NAT, Web GUI, CLI & SNMP'],
    ftth_maps:    ['Peta Topologi FTTH', 'Visualisasi Interaktif Jaringan Serat Optik POP → OLT → ODP → Pelanggan'],
    ftth:         ['Data Jaringan ODP (FTTH)', 'Kapasitas Socket Port Fisik, VLAN OLT, Alokasi Pelanggan & Peta Topologi Serat Optik'],
    radar_tikor:  ['Radar Tikor (ODP, Pelanggan & Terdekat)', 'Peta Koordinat GPS ODP FTTH, Pelanggan Aktif, Cluster Belum Bayar & Pencari Radius Terdekat'],
    vouchers:      ['Hotspot & Voucher Generator', 'Cetak Batch Voucher WiFi Hotspot, Manajemen Profil & Laporan Penjualan'],
    voucher_finance: ['Keuangan & Profitabilitas Voucher', 'Analisis Arus Kas Masuk, Komisi Mitra, Piutang Kasbon/Konsinyasi, Profit per Profil & Biaya Voucher'],
    voucher_monitor: ['Monitoring Sesi Voucher', 'Pantau aktivitas voucher online real-time dan riwayat sesi voucher offline'],
    voucher_expired: ['Voucher Expired', 'Daftar voucher yang sudah habis masa aktifnya / kedaluwarsa'],
    free_vouchers:   ['Data Voucher Gratis', 'Kelola voucher gratis, voucher tester & akun hotspot pelanggan ONT gratis'],
    voucher_sales: ['Penjualan Voucher (Kantor/System & Reseller)', 'Kasir POS Penjualan Kantor/Portal System, Distribusi Batch Reseller, Struk & Integrasi Kas Global'],
    tickets:       ['Tiket Gangguan & Teknisi SLA', 'Helpdesk Gangguan LOS/Redaman, Target SLA & Penugasan Teknisi Lapangan'],
    settings:     ['Pengaturan Logo, Sistem, Role & Audit', 'Studio Logo Aplikasi & Invoice, Identitas ISP, Gateway, Staff & Audit Keamanan'],
    saas_manager: ['Manajemen Sewa Billing SaaS & Tenant', 'Kelola ISP Penyewa, Kuota Paket, Masa Aktif & Tagihan Langganan Cloud'],
    saas_calculator: ['Kalkulator Modal & Margin Sewa SaaS', 'Simulasi Biaya Server VPS, Variabel, BEP & Proyeksi Laba Penyewaan Aplikasi'],
    system_guide: ['Panduan Alur Sistem & Auto-Docs', 'Dokumentasi Alur Tagihan, Voucher, Reseller, Buku Kas & Log Update Otomatis'],
  };

  const ROUTE_TO_MODULE = {
    dashboard: 'dashboard',
    customers: 'crm', customer_monitor: 'crm', bookings: 'crm', bookings_all: 'crm',
    bookings_booked: 'crm', bookings_scheduled: 'crm', bookings_installing: 'crm',
    bookings_ready: 'crm', bookings_activated: 'crm', bookings_cancelled: 'crm',
    free_customers: 'crm', tickets: 'crm',
    invoices: 'billing', customer_billing: 'billing', customer_settlements: 'billing', billing_cycle: 'billing',
    finance: 'finance', global_cashbook: 'finance', gateway: 'finance', tax_report: 'finance',
    payroll: 'hr', incentives: 'hr', incentives_deductions: 'hr', incentive_categories: 'hr', payroll_settings: 'hr',
    voucher_hub: 'hotspot', vouchers: 'hotspot', voucher_monitor: 'hotspot', voucher_sales: 'hotspot',
    voucher_expired: 'hotspot', free_vouchers: 'hotspot', voucher_finance: 'hotspot',
    mitra_hub: 'hotspot', reseller_partners: 'hotspot', biller_master: 'hotspot', reseller_topups: 'hotspot',
    reseller_billing_hub: 'hotspot', reseller_billing: 'hotspot', reseller_settlements: 'hotspot',
    radius: 'network', routers: 'network', radius_online: 'network', radius_logs: 'network',
    olt_remote: 'network', ftth_maps: 'network', ftth: 'network', radar_tikor: 'network',
    network_hub: 'network', noc: 'network',
    pops: 'master', master_hub: 'master', master_data: 'master', packages: 'master',
    settings: 'settings', system_hub: 'settings',
    saas_manager: 'saas', saas_calculator: 'saas',
    system_guide: 'dashboard',
  };

  function canAccessRoute(route) {
    if (!state.user) return true;
    const role = String(state.user.role || '').toLowerCase();
    if (role === 'superadmin') return true;
    const perms = state.user.permissions;
    if (!Array.isArray(perms) || !perms.length) return true;
    if (state.tenantInfo?.suspended && route === 'saas_manager' && role === 'admin') return true;
    const mod = ROUTE_TO_MODULE[route];
    if (!mod) return true;
    return perms.includes(mod);
  }

  function applyRoleSidebarAccess() {
    if (!state.user) return;
    document.querySelectorAll('#sidebarNav .nav-item[data-route]').forEach(btn => {
      const r = btn.getAttribute('data-route') || '';
      const ok = canAccessRoute(r);
      btn.dataset.rbacDenied = ok ? '0' : '1';
      btn.style.display = ok ? '' : 'none';
    });
    const bkWrap = document.getElementById('bookingSubmenuWrap');
    if (bkWrap) {
      const anyBk = [...bkWrap.querySelectorAll('.nav-subitem')].some(b => b.dataset.rbacDenied !== '1');
      bkWrap.style.display = anyBk ? '' : 'none';
    }
    const netWrap = document.getElementById('networkSubmenuWrap');
    if (netWrap) {
      const anyNet = [...netWrap.querySelectorAll('.nav-subitem')].some(b => b.dataset.rbacDenied !== '1');
      netWrap.style.display = anyNet ? '' : 'none';
    }
    document.querySelectorAll('#sidebarNav .nav-group[data-group]').forEach(grp => {
      const grpKey = grp.getAttribute('data-group');
      const isSaasHidden = grpKey === 'saas' && state.tenantInfo && !state.tenantInfo.is_landlord && !canAccessRoute('saas_manager');
      const anyVisible = !isSaasHidden && [...grp.querySelectorAll('.nav-item[data-route]')].some(b => b.dataset.rbacDenied !== '1');
      grp.style.display = anyVisible ? '' : 'none';
    });
    const ctaBtn = document.querySelector('.sidebar-cta-btn');
    if (ctaBtn) ctaBtn.style.display = canAccessRoute('customers') ? '' : 'none';
    document.querySelectorAll('#mobileBottomNav .mbn-item[data-route]').forEach(btn => {
      const r = btn.getAttribute('data-route') || '';
      btn.style.display = canAccessRoute(r) ? '' : 'none';
    });
  }

  async function refreshRolePermissions() {
    try {
      const me = await api('auth_me');
      if (me?.data?.user) {
        state.user = me.data.user;
        document.getElementById('userRoleLabel').textContent = state.user.role_label || state.user.role;
      }
      applyRoleSidebarAccess();
    } catch (_) {}
  }

  async function api(action, { method = 'GET', body = null, params = {}, signal, timeoutMs = 30000 } = {}) {
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      throw new Error('Tidak ada koneksi internet. Periksa jaringan Anda.');
    }
    const url = new URL('api.php', window.location.href);
    url.searchParams.set('action', action);
    if (state.selectedPopId && !('pop_id' in params) && !action.startsWith('auth_')) {
      url.searchParams.set('pop_id', state.selectedPopId);
    }
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, v);
    });

    const ac = typeof AbortController !== 'undefined' ? new AbortController() : null;
    let timedOut = false;
    const onExtAbort = () => { if (ac) ac.abort(); };
    if (signal && ac) {
      if (signal.aborted) ac.abort();
      else signal.addEventListener('abort', onExtAbort, { once: true });
    }
    const timer = (ac && timeoutMs > 0) ? setTimeout(() => { timedOut = true; ac.abort(); }, timeoutMs) : null;

    const opts = { method, headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: ac ? ac.signal : signal };
    if (body !== null) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }

    let res;
    try {
      res = await fetch(url.toString(), opts);
    } catch (error) {
      if (timedOut) {
        throw new Error('Koneksi ke server timeout (30 detik). Periksa jaringan lalu coba lagi.');
      }
      if (error && error.name === 'AbortError') throw error;
      throw new Error('Tidak dapat terhubung ke server. Periksa koneksi dan coba lagi.');
    } finally {
      if (timer) clearTimeout(timer);
      if (signal && ac) signal.removeEventListener('abort', onExtAbort);
    }

    const fallbackMsg = res.status === 429
      ? 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.'
      : (res.status >= 502 ? `Server sedang sibuk (${res.status}). Silakan coba lagi.` : 'Respons server tidak valid.');
    const json = await res.json().catch(() => ({ success: false, message: fallbackMsg }));
    if (!res.ok || !json.success) {
      if (res.status === 401 && action !== 'auth_login') {
        state.user = null;
        showAuthOverlay();
      } else if (res.status === 402 && json.tenant_suspended) {
        state.tenantInfo = { ...(state.tenantInfo || {}), suspended: true, suspend_reason: json.message || state.tenantInfo?.suspend_reason || '' };
        if (state.route !== 'saas_manager') {
          setTimeout(() => navigate('saas_manager'), 0);
        }
      }
      throw new Error(json.message || 'Terjadi kesalahan pada server.');
    }
    if (String(method).toUpperCase() === 'POST' && !action.startsWith('auth_')) {
      scheduleBadgeRefresh();
    }
    return json;
  }

  let _badgeRefreshTimer = null;
  function scheduleBadgeRefresh() {
    if (_badgeRefreshTimer) clearTimeout(_badgeRefreshTimer);
    _badgeRefreshTimer = setTimeout(() => {
      refreshNavBadges().catch(() => {});
    }, 260);
  }

  function syncNavBadges(b) {
    if (!b || typeof b !== 'object') return;
    state.navBadges = b;
    const setPill = (id, text, show = true, cls = null) => {
      const el = document.getElementById(id);
      if (!el) return;
      el.textContent = text;
      el.style.display = show ? 'inline-flex' : 'none';
      if (cls !== null) {
        el.className = `nav-pill ${cls}`.trim();
      }
    };
    setPill('badgeCustTotal', b.customers_total ?? 0, true);
    setPill('badgeCustomerOnline', `${b.customers_online || 0} ON`, Number(b.customers_online || 0) > 0);
    setPill('badgeOverdue', b.overdue_count ?? 0, Number(b.overdue_count || 0) > 0);
    setPill('badgeTickets', b.open_tickets ?? 0, Number(b.open_tickets || 0) > 0);
    setPill('badgeCustomerBilling', b.cust_pending_settle ?? 0, Number(b.cust_pending_settle || 0) > 0);
    setPill('badgeCustomerSettlements', b.cust_pending_settle ?? 0, Number(b.cust_pending_settle || 0) > 0);
    if (b.booking_stats) {
      const bs = b.booking_stats;
      setPill('badgeBookings', bs.open_pipeline ?? 0, Number(bs.open_pipeline || 0) > 0);
      setPill('badgeBkAll', bs.total ?? 0, true);
      setPill('badgeBkBooked', bs.booked ?? 0, Number(bs.booked || 0) > 0);
      setPill('badgeBkScheduled', bs.survey_scheduled ?? 0, Number(bs.survey_scheduled || 0) > 0);
      setPill('badgeBkInstalling', bs.installing ?? 0, Number(bs.installing || 0) > 0);
      setPill('badgeBkReady', bs.installed_pending_activation ?? 0, Number(bs.installed_pending_activation || 0) > 0);
      setPill('badgeBkCancelled', bs.cancelled ?? 0, Number(bs.cancelled || 0) > 0);
    }
    const vOn = Number(b.voucher_online || 0);
    setPill('badgeHotspotHub', vOn > 0 ? `${vOn} ON` : '5 TAB', true, vOn > 0 ? 'gold' : '');
    const tPend = Number(b.topup_pending || 0);
    setPill('badgeMitraHub', tPend > 0 ? `${tPend} TOPUP` : '3 TAB', true, tPend > 0 ? 'gold' : '');
    const rPend = Number(b.reseller_pending_settle || 0);
    const rUnp = Number(b.reseller_unpaid || 0);
    setPill(
      'badgeResellerFinHub',
      rPend > 0 ? `${rPend} VALIDASI` : (rUnp > 0 ? `${rUnp} TAGIH` : '3 TAB'),
      true,
      rPend > 0 ? 'gold' : (rUnp > 0 ? 'danger' : '')
    );
    if (window.Views && typeof window.Views.syncActiveHubBadges === 'function') {
      try { window.Views.syncActiveHubBadges(); } catch (_) {}
    }
  }

  async function refreshNavBadges() {
    if (!state.user) return null;
    const res = await api('nav_badges');
    if (res?.data) syncNavBadges(res.data);
    return res?.data || null;
  }

  async function uploadFile(action, formData, timeoutMs = 60000) {
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      throw new Error('Tidak ada koneksi internet. Gagal mengunggah file.');
    }
    const url = new URL('api.php', window.location.href);
    url.searchParams.set('action', action);
    const ac = typeof AbortController !== 'undefined' ? new AbortController() : null;
    let timedOut = false;
    const timer = (ac && timeoutMs > 0) ? setTimeout(() => { timedOut = true; ac.abort(); }, timeoutMs) : null;
    let res;
    try {
      res = await fetch(url.toString(), {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData,
        ...(ac ? { signal: ac.signal } : {}),
      });
    } catch (_) {
      if (timedOut) throw new Error('Upload timeout. Silakan coba lagi.');
      throw new Error('Gagal terhubung ke server saat mengunggah file.');
    } finally {
      if (timer) clearTimeout(timer);
    }
    const json = await res.json().catch(() => ({ success: false, message: 'Respons server tidak valid.' }));
    if (!res.ok || !json.success) {
      if (res.status === 401) {
        state.user = null;
        showAuthOverlay();
      }
      throw new Error(json.message || 'Gagal mengunggah file.');
    }
    return json;
  }

  function adaptLogoContrast(img) {
    if (!img || !img.complete || !img.naturalWidth) return;
    try {
      const c = document.createElement('canvas');
      const w = 48;
      const h = Math.max(12, Math.min(48, Math.round((img.naturalHeight / img.naturalWidth) * w)));
      c.width = w;
      c.height = h;
      const ctx = c.getContext('2d', { willReadFrequently: true });
      if (!ctx) return;
      ctx.drawImage(img, 0, 0, w, h);
      const data = ctx.getImageData(0, 0, w, h).data;
      let lumSum = 0;
      let samples = 0;
      let lightPx = 0;
      let darkPx = 0;
      for (let i = 0; i < data.length; i += 4) {
        if (data[i + 3] < 45) continue;
        const lum = 0.299 * data[i] + 0.587 * data[i + 1] + 0.114 * data[i + 2];
        lumSum += lum;
        samples++;
        if (lum >= 190) lightPx++;
        else if (lum <= 75) darkPx++;
      }
      if (samples === 0) return;
      const avgLum = lumSum / samples;
      const whiteRatio = lightPx / samples;
      const darkRatio = darkPx / samples;
      let tone = 'balanced';
      if (avgLum >= 190 || (whiteRatio >= 0.52 && darkRatio <= 0.15)) tone = 'light';
      else if (avgLum <= 75 || (darkRatio >= 0.58 && whiteRatio <= 0.15)) tone = 'dark';
      img.dataset.logoTone = tone;
      const wrap = img.closest('.brand-logo-wrap');
      if (wrap) wrap.dataset.logoTone = tone;
    } catch (_) {}
  }

  function renderBrandMarkHtml(b, context = 'sidebar') {
    const cfg = b || {};
    const name = cfg.isp_name || state.ispName || 'VizBill';
    const sub = cfg.isp_tagline || 'Enterprise RADIUS Billing & AI NOC';
    const logoUrl = (cfg.app_logo_url || '').trim();
    const ver = cfg.app_logo_version ? `?t=${encodeURIComponent(cfg.app_logo_version)}` : '';
    const mode = cfg.app_logo_mode || 'icon_and_text';
    const baseH = Math.max(14, Math.min(120, Number(cfg.app_logo_height || 36)));
    const height = context === 'auth' ? Math.min(150, Math.round(baseH * 1.25)) : baseH;
    const radius = Math.max(0, Math.min(99, Number(cfg.app_logo_radius ?? 10)));
    const bg = cfg.app_logo_bg || 'transparent';
    const tone = ['light', 'dark', 'balanced'].includes(cfg.app_logo_tone) ? cfg.app_logo_tone : 'balanced';

    const bgStyle = bg === 'white'
      ? 'background:#ffffff;padding:4px 7px;box-shadow:0 2px 10px rgba(15,23,42,0.12);'
      : bg === 'dark'
        ? 'background:#0f172a;padding:4px 7px;border:1px solid rgba(148,163,184,0.22);'
        : bg === 'glass'
          ? 'padding:4px 7px;'
          : 'background:transparent;padding:0;';

    const titleStyle = context === 'sidebar' ? 'font-size:15px;' : '';
    const subStyle = context === 'sidebar' ? 'font-size:9.5px;' : '';

    if (logoUrl) {
      const maxW = mode === 'logo_only'
        ? (context === 'auth' ? Math.min(420, Math.max(220, Math.round(height * 5.5))) : Math.min(236, Math.max(160, Math.round(height * 5.2))))
        : (context === 'auth' ? Math.min(280, Math.max(180, Math.round(height * 4.5))) : Math.min(185, Math.max(135, Math.round(height * 3.8))));
      const imgHtml = `<div class="brand-logo-wrap" data-logo-bg="${esc(bg)}" data-logo-tone="${esc(tone)}" style="display:inline-flex;align-items:center;justify-content:center;max-width:100%;border-radius:${radius}px;${bgStyle}flex-shrink:0;">
        <img class="brand-logo-img" data-logo-tone="${esc(tone)}" onload="App.adaptLogoContrast(this)" src="${esc(logoUrl + ver)}" alt="${esc(name)}" style="height:${height}px;max-width:min(100%,${maxW}px);width:auto;object-fit:contain;display:block;border-radius:${Math.max(0, radius - 2)}px;">
      </div>`;
      if (mode === 'logo_only') return imgHtml;
      return `${imgHtml}<div style="min-width:0;"><div class="brand-title" style="${titleStyle}">${esc(name)}</div><div class="brand-sub" style="${subStyle}">${esc(sub)}</div></div>`;
    }

    const initial = (name.trim()[0] || 'V').toUpperCase();
    const iconStyle = context === 'sidebar' ? 'width:36px;height:36px;font-size:15px;' : '';
    return `<div class="brand-icon" style="${iconStyle}border-radius:${radius}px;">${esc(initial)}</div>
      <div style="min-width:0;"><div class="brand-title" style="${titleStyle}">${esc(name)}</div><div class="brand-sub" style="${subStyle}">${esc(sub)}</div></div>`;
  }

  function applyBranding(branding) {
    if (!branding || typeof branding !== 'object') return;
    state.branding = { ...state.branding, ...branding };
    if (state.branding.isp_name) state.ispName = state.branding.isp_name;

    const sb = document.getElementById('sidebarBrandMark');
    if (sb) sb.innerHTML = renderBrandMarkHtml(state.branding, 'sidebar');
    const ab = document.getElementById('authBrandMark');
    if (ab) ab.innerHTML = renderBrandMarkHtml(state.branding, 'auth');

    const titleName = state.branding.isp_name || 'VizBill';
    const titleTag = state.branding.isp_tagline || 'Smart Enterprise Multi-POP RADIUS Billing & NOC';
    document.title = `${titleName} — ${titleTag}`;

    const fav = document.getElementById('appFavicon');
    const favUrl = (state.branding.effective_favicon || state.branding.app_favicon_url || state.branding.app_logo_url || '').trim();
    if (fav && favUrl) {
      fav.href = favUrl + (state.branding.app_logo_version ? `?t=${encodeURIComponent(state.branding.app_logo_version)}` : `?t=${Date.now()}`);
    }
  }

  function canViewMoney() {
    const u = state.user;
    if (!u) return false;
    if (String(u.role || '').toLowerCase() === 'superadmin') return true;
    if (typeof u.can_view_money === 'boolean') return u.can_view_money;
    const perms = Array.isArray(u.permissions) ? u.permissions : [];
    return perms.includes('money');
  }

  function fmtRp(val) {
    if (!canViewMoney()) return '••••';
    if (val === null || val === undefined || val === '') return 'Rp 0';
    const n = Math.round(Number(val || 0));
    return 'Rp ' + n.toLocaleString('id-ID');
  }

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function escJs(str) {
    return String(str ?? '')
      .replace(/\\/g, '\\\\')
      .replace(/'/g, "\\'")
      .replace(/\r?\n/g, ' ')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function statusBadge(st) {
    const map = {
      active:      ['badge-success', '● Aktif'],
      paid:        ['badge-success', '✓ Lunas'],
      healthy:     ['badge-success', '● Sehat'],
      online:      ['badge-success', '● Online'],
      delivered:   ['badge-success', '✓ Terkirim'],
      resolved:    ['badge-success', '✓ Selesai'],
      unused:      ['badge-info',    '● Siap Pakai'],
      pending:     ['badge-warning', '◷ Pending'],
      unpaid:      ['badge-warning', '◷ Belum Bayar'],
      in_progress: ['badge-info',    '⚙ Diproses'],
      warning:     ['badge-warning', '▲ Waspada'],
      open:        ['badge-warning', '● Terbuka'],
      isolated:    ['badge-danger',  '✕ Terisolir'],
      overdue:     ['badge-danger',  '! Jatuh Tempo'],
      critical:    ['badge-danger',  '! Kritis'],
      offline:     ['badge-danger',  '✕ Offline'],
      suspended:   ['badge-warning', '⏸ Cuti / Suspend'],
      terminated:  ['badge-danger',  '⛔ Berhenti'],
      written_off: ['badge-muted',   '📄 Dihapus Buku'],
      cancelled:   ['badge-muted',   '✕ Dibatalkan'],
      used:        ['badge-muted',   'Terpakai'],
      expired:     ['badge-muted',   'Kedaluwarsa'],
      urgent:      ['badge-danger',  'URGENT'],
      high:        ['badge-warning', 'HIGH'],
      normal:      ['badge-info',    'NORMAL'],
      low:         ['badge-muted',   'LOW'],
      'access-accept':  ['badge-success', '✓ Access-Accept'],
      'access-reject':  ['badge-danger',  '✕ Access-Reject'],
      'disconnect-ack': ['badge-warning', '⚡ Disconnect-ACK'],
      'coa-ack':        ['badge-info',    '⚡ CoA-ACK'],
      draft:            ['badge-muted',   '✎ Draft'],
      approved:         ['badge-info',    '✓ Approved'],
      inactive:         ['badge-muted',   'Nonaktif'],
      partial:          ['badge-purple',  '◐ Bayar Sebagian'],
      fulfilled:        ['badge-success', '✓ Ditepati'],
      breached:         ['badge-danger',  '! Wanprestasi'],
      cancelled:        ['badge-muted',   'Dibatalkan'],
      booked:                       ['badge-warning', '1. Booking Masuk'],
      survey_scheduled:             ['badge-info',    '2. Terjadwal Survey'],
      installing:                   ['badge-purple',  '3. Proses Instalasi'],
      installed_pending_activation: ['badge-gold',    '4. Siap Aktivasi'],
      activated:                    ['badge-success', '5. Aktif & Online'],
    };
    const [cls, lbl] = map[String(st || '').toLowerCase()] || ['badge-muted', st || '-'];
    return `<span class="badge ${cls}">${esc(lbl)}</span>`;
  }

  function opticalBadge(dbm) {
    if (dbm === null || dbm === undefined || dbm === '' || Number(dbm) === 0 || Number.isNaN(Number(dbm))) {
      return '<span class="badge badge-muted mono">Belum diukur</span>';
    }
    const v = Number(dbm);
    if (v <= -26) return `<span class="badge badge-danger mono">${v.toFixed(1)} dBm</span>`;
    if (v <= -24) return `<span class="badge badge-warning mono">${v.toFixed(1)} dBm</span>`;
    return `<span class="badge badge-success mono">${v.toFixed(1)} dBm</span>`;
  }

  function toast(message, type = 'info') {
    const stack = document.getElementById('toastStack');
    const el = document.createElement('div');
    el.className = `toast ${type}`;
    const icon = type === 'success' ? '✓' : (type === 'error' ? '✕' : (type === 'warning' ? '!' : '✦'));
    el.innerHTML = `<span style="font-weight:800;">${icon}</span><span>${esc(message)}</span>`;
    stack.appendChild(el);
    setTimeout(() => {
      el.style.opacity = '0';
      el.style.transform = 'translateX(20px)';
      el.style.transition = 'all 0.25s ease';
      setTimeout(() => el.remove(), 260);
    }, 3800);
  }

  function openModal(title, bodyHtml, widthPx = 640) {
    const root = document.getElementById('modalRoot');
    root.innerHTML = `
      <div class="modal-backdrop" id="activeModalBackdrop">
        <div class="modal-box" style="max-width:${widthPx}px;">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;padding-bottom:12px;border-bottom:1px solid var(--border);">
            <h3 style="margin:0;font-size:17px;font-weight:700;">${esc(title)}</h3>
            <button class="btn btn-ghost btn-icon" onclick="App.closeModal()">✕</button>
          </div>
          ${bodyHtml}
        </div>
      </div>`;
    document.getElementById('activeModalBackdrop').addEventListener('click', (e) => {
      if (e.target.id === 'activeModalBackdrop') closeModal();
    });
  }

  function closeModal() {
    document.getElementById('modalRoot').innerHTML = '';
  }

  function openDrawer(title, bodyHtml) {
    const root = document.getElementById('drawerRoot');
    root.innerHTML = `
      <div class="drawer-backdrop" id="activeDrawerBackdrop">
        <div class="drawer-panel">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;padding-bottom:12px;border-bottom:1px solid var(--border);">
            <h3 style="margin:0;font-size:17px;font-weight:700;">${esc(title)}</h3>
            <button class="btn btn-ghost btn-icon" onclick="App.closeDrawer()">✕</button>
          </div>
          ${bodyHtml}
        </div>
      </div>`;
    document.getElementById('activeDrawerBackdrop').addEventListener('click', (e) => {
      if (e.target.id === 'activeDrawerBackdrop') closeDrawer();
    });
  }

  function closeDrawer() {
    document.getElementById('drawerRoot').innerHTML = '';
  }

  let sidebarOpener;

  function setSidebarOpen(isOpen) {
    const sb = document.getElementById('sidebar');
    const bd = document.getElementById('sidebarBackdrop');
    if (!sb) return;
    const wasOpen = sb.classList.contains('open');
    sb.classList.toggle('open', isOpen);
    if (bd) bd.classList.toggle('open', isOpen);
    document.querySelectorAll('button[aria-controls="sidebar"]').forEach(button => {
      button.setAttribute('aria-expanded', String(isOpen));
    });
    if (isOpen && !wasOpen) {
      sidebarOpener = document.activeElement;
      sb.querySelector('.sidebar-header button')?.focus();
    } else if (!isOpen && wasOpen) {
      sidebarOpener?.focus();
      sidebarOpener = null;
    }
  }

  function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    setSidebarOpen(!sidebar?.classList.contains('open'));
  }

  let _deferredInstallPrompt = null;
  function setupPwa(signal) {
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.register('./sw.js').catch(() => {});
    }
    window.addEventListener('beforeinstallprompt', (e) => {
      e.preventDefault();
      _deferredInstallPrompt = e;
      const btn = document.getElementById('pwaInstallBtn');
      if (btn) btn.style.display = 'inline-flex';
    }, { signal });
    window.addEventListener('appinstalled', () => {
      _deferredInstallPrompt = null;
      const btn = document.getElementById('pwaInstallBtn');
      if (btn) btn.style.display = 'none';
      toast('EXRadius berhasil diinstall sebagai aplikasi!', 'success');
    }, { signal });
  }

  async function installPwa() {
    if (!_deferredInstallPrompt) {
      toast('Buka menu browser (⋮) lalu pilih "Tambahkan ke Layar Utama / Install App".', 'info');
      return;
    }
    _deferredInstallPrompt.prompt();
    try {
      await _deferredInstallPrompt.userChoice;
    } catch (_) {}
    _deferredInstallPrompt = null;
    const btn = document.getElementById('pwaInstallBtn');
    if (btn) btn.style.display = 'none';
  }

  const THEMES = [
    { id: 'light', name: 'EXRadius Flame & Obsidian', mode: 'Terang', desc: 'Putih korporat bersih, obsidian & aksen oranye menyala EXRadius', bg: '#f7f8fa', card: '#ffffff', accent: '#ea580c', swatch: '#ea580c', accent2: '#0f172a' },
  ];

  function getThemeMeta() {
    return THEMES[0];
  }

  function updateThemeButtonLabel() {}

  function applySidebarTheme(mode = null) {
    let target = mode;
    if (!target) {
      try { target = localStorage.getItem('vizbill_sidebar_mode'); } catch (_) {}
    }
    const isDark = target !== 'light';
    const sb = document.getElementById('sidebar');
    if (sb) {
      sb.classList.toggle('sidebar-dark', isDark);
    }
    const btn = document.getElementById('sidebarThemeBtn');
    if (btn) {
      btn.textContent = isDark ? '☀️ Terang' : '🌙 Gelap';
      btn.title = isDark ? 'Ubah sidebar ke Mode Terang' : 'Ubah sidebar ke Mode Gelap';
    }
    return isDark ? 'dark' : 'light';
  }

  function toggleSidebarTheme() {
    const sb = document.getElementById('sidebar');
    const next = (sb && sb.classList.contains('sidebar-dark')) ? 'light' : 'dark';
    try { localStorage.setItem('vizbill_sidebar_mode', next); } catch (_) {}
    applySidebarTheme(next);
    return next;
  }

  function setTheme(_themeId = 'light', { persist = true } = {}) {
    const meta = THEMES[0];
    document.documentElement.setAttribute('data-theme', 'light');
    if (persist) {
      try { localStorage.setItem('nexabill_theme', 'light'); } catch (_) {}
    }
    return meta;
  }

  function toggleTheme() {
    setTheme('light', { persist: true });
    applySidebarTheme();
  }

  async function saveThemeAsCompanyDefault() {
    setTheme('light', { persist: true });
    applySidebarTheme();
  }

  function openThemePicker() {
    setTheme('light', { persist: true });
    applySidebarTheme();
  }

  function showAuthOverlay() {
    const overlay = document.getElementById('authOverlay');
    const shell = document.getElementById('appShell');
    if (!overlay || !shell) return;
    navigationRevision++;
    state.user = null;
    overlay.style.display = 'flex';
    shell.style.display = 'none';
    document.getElementById('dashboardMain').replaceChildren();
    if (state.telemetryTimer) clearInterval(state.telemetryTimer);
    window.dispatchEvent(new CustomEvent('exradius:auth-state', { detail: { authenticated: false } }));
  }

  function applySidebarSaasContext() {
    const info = state.tenantInfo || {};
    const isTenant = info.is_landlord === false && (info.slug || 'default') !== 'default';
    const sub = info.subscription || {};

    const saasGroupTitle = document.getElementById('saasGroupTitleText');
    const saasNavText = document.getElementById('saasManagerNavText');
    const saasNavPill = document.getElementById('saasManagerNavPill');
    const saasShortcut = document.getElementById('saasPortalShortcut');
    const planCard = document.getElementById('sidebarTenantPlanCard');
    const planText = document.getElementById('sidebarTenantPlanText');

    if (isTenant) {
      if (saasGroupTitle) saasGroupTitle.textContent = 'Langganan Saya';
      if (saasNavText) saasNavText.textContent = 'Paket, Kuota & Tagihan';
      if (saasNavPill) {
        saasNavPill.textContent = String(sub.plan_name || 'AKTIF').slice(0, 12).toUpperCase();
        saasNavPill.className = info.suspended ? 'nav-pill danger' : 'nav-pill gold';
      }
      if (saasShortcut) saasShortcut.style.display = 'none';
      if (planCard) {
        planCard.style.display = 'flex';
        planCard.classList.toggle('suspended', Boolean(info.suspended));
      }
      if (planText) {
        planText.textContent = info.suspended
          ? 'Langganan Kedaluwarsa'
          : `${sub.plan_name || 'Paket Aktif'} • s/d ${sub.expires_at || '-'}`;
      }
      ROUTE_META.saas_manager = [
        'Paket, Kuota & Tagihan Langganan',
        'Status Kuota Aktif, Masa Berlaku Sewa, Upgrade Paket & Pembayaran Tagihan SaaS',
      ];
    } else {
      if (saasGroupTitle) saasGroupTitle.textContent = 'Platform SaaS';
      if (saasNavText) saasNavText.textContent = 'Sewa SaaS & Tenant';
      if (saasNavPill) {
        saasNavPill.textContent = 'SAAS';
        saasNavPill.className = 'nav-pill';
      }
      if (saasShortcut) saasShortcut.style.display = '';
      if (planCard) planCard.style.display = 'none';
      ROUTE_META.saas_manager = [
        'Manajemen Sewa Billing SaaS & Tenant',
        'Kelola ISP Penyewa, Kuota Paket, Masa Aktif & Tagihan Langganan Cloud',
      ];
    }
    renderTenantBillingAlert();
  }

  function renderTenantBillingAlert() {
    const strip = document.getElementById('tenantBillingAlertStrip');
    const tBadge = document.getElementById('tenantSubBadge');
    const info = state.tenantInfo || {};
    const isTenant = info.is_landlord === false && (info.slug || 'default') !== 'default';
    if (!isTenant || !state.user) {
      if (strip) { strip.style.display = 'none'; strip.innerHTML = ''; }
      if (tBadge) tBadge.style.display = 'none';
      return;
    }

    const sub = info.subscription || {};
    const alertObj = sub.billing_alert || {};
    const sev = String(alertObj.severity || (info.suspended ? 'danger' : 'none'));
    const daysLeft = Number(sub.days_left ?? 0);

    if (tBadge) {
      tBadge.style.display = 'inline-flex';
      if (sev === 'danger') {
        tBadge.className = 'badge badge-danger';
        tBadge.textContent = info.suspended ? '⛔ Workspace Terisolir • Bayar' : `🚨 Expired / Jatuh Tempo (${sub.plan_name || 'SaaS'})`;
      } else if (sev === 'warning') {
        tBadge.className = 'badge badge-warning';
        const cnt = Number(alertObj.unpaid_count || 0);
        tBadge.textContent = cnt > 0 ? `⚠️ ${cnt} Tagihan Sewa • ${daysLeft} hr lagi` : `⚠️ ${sub.plan_name || 'SaaS'} • ${daysLeft} hr lagi`;
      } else if (sev === 'pending') {
        tBadge.className = 'badge badge-gold';
        tBadge.textContent = `⏳ Verifikasi Pembayaran (${sub.plan_name || 'SaaS'})`;
      } else {
        tBadge.className = 'badge badge-info';
        tBadge.textContent = `🏢 ${sub.slug || info.slug} (${sub.plan_name || 'SaaS'} • s/d ${sub.expires_at || '-'})`;
      }
    }

    if (!strip) return;
    if (!alertObj.show && !info.suspended) {
      strip.style.display = 'none';
      strip.innerHTML = '';
      return;
    }

    const dismissKey = `exradius_tenant_alert_dismissed_${info.slug || 'default'}_${sev}_${alertObj.primary_invoice_id || 0}_${sub.expires_at || ''}`;
    let dismissed = false;
    if (alertObj.dismissible) {
      try { dismissed = sessionStorage.getItem(dismissKey) === '1'; } catch (_) {}
    }
    if (dismissed) {
      strip.style.display = 'none';
      strip.innerHTML = '';
      return;
    }

    const role = String(state.user?.role || '').toLowerCase();
    const canPaySaas = role === 'superadmin' || role === 'admin';
    const invId = Number(alertObj.primary_invoice_id || 0);
    const icon = sev === 'danger' ? '🚨' : (sev === 'warning' ? '⚠️' : (sev === 'pending' ? '⏳' : '🔔'));
    const title = alertObj.title || (info.suspended ? 'Akses Workspace Ditangguhkan' : 'Pengingat Pembayaran Langganan');
    const msg = alertObj.message || info.suspend_reason || '';
    const ctaLbl = alertObj.cta_label || 'Bayar Sekarang';

    strip.className = `tenant-billing-strip tenant-billing-strip--${sev}`;
    strip.style.display = 'flex';
    strip.innerHTML = `
      <div class="tbs-left">
        <span class="tbs-icon">${icon}</span>
        <div style="min-width:0;">
          <b>${esc(title)}</b>
          ${msg ? `<span class="text-secondary" style="margin-left:6px;">${esc(msg)}</span>` : ''}
        </div>
      </div>
      <div class="tbs-actions">
        ${canPaySaas
          ? (invId > 0
            ? `<button type="button" class="btn ${sev === 'danger' ? 'btn-danger' : 'btn-primary'} btn-sm" onclick="App.payTenantSubscription(${invId})">💳 ${esc(ctaLbl)}</button>
               <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('saas_manager')">Detail Tagihan</button>`
            : `<button type="button" class="btn ${sev === 'danger' ? 'btn-danger' : 'btn-primary'} btn-sm" onclick="App.navigate('saas_manager')">💳 ${esc(ctaLbl)}</button>`)
          : `<span class="badge badge-muted" style="font-size:11px;">Hubungi Admin ISP Anda untuk pelunasan tagihan</span>`
        }
        ${alertObj.dismissible
          ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:3px 8px;" onclick="App.dismissTenantBillingAlert('${escJs(dismissKey)}')" title="Tutup pengingat sementara sesi ini">✕</button>`
          : ''
        }
      </div>
    `;
  }

  function dismissTenantBillingAlert(key) {
    try { if (key) sessionStorage.setItem(key, '1'); } catch (_) {}
    const strip = document.getElementById('tenantBillingAlertStrip');
    if (strip) { strip.style.display = 'none'; strip.innerHTML = ''; }
  }

  async function payTenantSubscription(invId = 0) {
    try {
      if (window.Views && typeof window.Views.ensureRoute === 'function') {
        await window.Views.ensureRoute('saas_manager');
      }
      if (invId > 0 && window.Views && typeof window.Views.openTenantPayModal === 'function') {
        return await window.Views.openTenantPayModal(invId);
      }
    } catch (_) {}
    return navigate('saas_manager');
  }

  async function refreshTenantBillingBanner() {
    const info = state.tenantInfo || {};
    if (info.is_landlord !== false || (info.slug || 'default') === 'default') return null;
    try {
      const r = await api('saas_subscription_status');
      const sub = r?.data || null;
      if (sub) {
        state.tenantInfo = {
          ...info,
          suspended: Boolean(sub.suspended),
          suspend_reason: String(sub.suspend_reason || ''),
          subscription: sub,
        };
        applySidebarSaasContext();
      }
      return sub;
    } catch (_) {
      return null;
    }
  }

  function showAppShell() {
    document.getElementById('authOverlay').style.display = 'none';
    document.getElementById('appShell').style.display = 'flex';
    const host = document.getElementById('dashboardMain');
    if (!host.firstElementChild) showViewLoading(host, 'Menyiapkan dashboard…');
    if (state.user) {
      document.getElementById('userFullName').textContent = state.user.full_name;
      document.getElementById('userRoleLabel').textContent = state.user.role_label || state.user.role;
      const av = document.getElementById('userAvatar');
      av.textContent = (state.user.full_name || 'A')[0].toUpperCase();
      av.style.background = (state.user.avatar_color && !['#00d4ff', '#ea580c'].includes(state.user.avatar_color)) ? state.user.avatar_color : '#1e293b';
      av.style.color = '#ffffff';
    }
    applyBranding(state.branding);
    applySidebarSaasContext();
    applyRoleSidebarAccess();
    document.getElementById('dbDriverBadge').textContent = state.dbDriver;
    window.dispatchEvent(new CustomEvent('exradius:auth-state', { detail: { authenticated: true } }));
    startLiveTicker();
  }

  async function prefetchReferenceData() {
    try {
      const [popsRes, pkgs, rtrs, odps, mRef] = await Promise.all([
        api('pops'),
        api('packages'),
        api('router_resources').catch(() => null),
        api('odps'),
        api('master_references').catch(() => null),
      ]);
      state.cache.pops = (popsRes.data && popsRes.data.items) || [];
      state.cache.packages = pkgs.data || [];
      state.cache.routers = (rtrs && rtrs.data) || [];
      state.cache.odps = odps.data || [];
      if (mRef && mRef.data) {
        state.cache.areas = mRef.data.areas || [];
        state.cache.ontModels = mRef.data.ont_models || [];
        state.cache.ontStockReady = mRef.data.ont_stock_ready || [];
      }
      renderPopSwitcher(popsRes.data && popsRes.data.locked_pop_id);
    } catch (_) {}
  }

  function renderPopSwitcher(lockedPopId = null) {
    const sel = document.getElementById('globalPopSelect');
    if (!sel) return;
    if (lockedPopId) {
      state.selectedPopId = String(lockedPopId);
      const p = state.cache.pops.find(x => String(x.id) === String(lockedPopId));
      sel.innerHTML = `<option value="${lockedPopId}">🔒 ${esc(p ? p.code + ' — ' + p.city : 'POP Terkunci')}</option>`;
      sel.disabled = true;
    } else {
      sel.disabled = false;
      sel.innerHTML = `<option value="">🌐 Semua POP (${state.cache.pops.length})</option>` +
        state.cache.pops.map(p => `<option value="${p.id}" ${String(state.selectedPopId) === String(p.id) ? 'selected' : ''}>📍 ${esc(p.code)} — ${esc(p.city)}</option>`).join('');
    }
  }

  function setGlobalPop(popId) {
    state.selectedPopId = String(popId || '');
    const sel = document.getElementById('globalPopSelect');
    if (sel && sel.value !== state.selectedPopId) sel.value = state.selectedPopId;
    const found = state.cache.pops.find(p => String(p.id) === state.selectedPopId);
    toast(found ? `Tampilan difokuskan ke ${found.code} (${found.name})` : 'Menampilkan seluruh POP (Nasional)', 'info');
    refreshNavBadges().catch(() => {});
    navigate(state.route);
  }

  function formatThroughputPill(rxMbps) {
    const val = Number(rxMbps || 0);
    return val >= 1000 ? `NOC Live • ${(val / 1000).toFixed(2)} Gbps DL` : `NOC Live • ${Math.round(val)} Mbps DL`;
  }

  function syncTelemetrySnapshot(tel) {
    if (!tel) return;
    const rx = Math.max(0, Number(tel.total_rx_mbps || 0));
    const tx = Math.max(0, Number(tel.total_tx_mbps || 0));
    const popKey = String(state.selectedPopId || '');
    const routers = tel.routers || [];

    state.nocBaseRx = rx;
    state.nocBaseTx = tx;
    state.nocHasSim = routers.some(r => (r.mode || 'simulator') === 'simulator' && r.status === 'online');
    if (routers.length) state.cache.routers = routers;

    const resetSeries = state.telemetryPopKey !== popKey;
    state.telemetryPopKey = popKey;

    if (resetSeries) {
      state.rxSeries = [];
      state.txSeries = [];
      for (let i = 11; i >= 1; i--) {
        const factor = state.nocHasSim ? (0.94 + Math.random() * 0.12) : 1;
        state.rxSeries.push(Math.round(rx * factor));
        state.txSeries.push(Math.round(tx * factor));
      }
      state.rxSeries.push(Math.round(rx));
      state.txSeries.push(Math.round(tx));
    } else {
      state.rxSeries.push(Math.round(rx));
      state.txSeries.push(Math.round(tx));
      if (state.rxSeries.length > 20) state.rxSeries.shift();
      if (state.txSeries.length > 20) state.txSeries.shift();
    }

    const lbl = document.getElementById('liveThroughputText');
    if (lbl) lbl.textContent = formatThroughputPill(rx);

    const rxBadge = document.getElementById('nocTotalRxBadge');
    if (rxBadge) rxBadge.textContent = `Total RX: ${rx.toFixed(2)} Mbps`;
    const txBadge = document.getElementById('nocTotalTxBadge');
    if (txBadge) txBadge.textContent = `Total TX: ${tx.toFixed(2)} Mbps`;
    const sessBadge = document.getElementById('nocOnlineSessionsBadge');
    if (sessBadge) {
      const totalOnline = routers.reduce((acc, r) => acc + Number(r.active_sessions || 0), 0);
      sessBadge.textContent = `${totalOnline} Sesi Online`;
    }

    // Live-update router card metrics without re-rendering whole page
    routers.forEach(r => {
      const cpuTxt = document.querySelector(`[data-router-cpu-txt="${r.id}"]`);
      const cpuBar = document.querySelector(`[data-router-cpu-bar="${r.id}"]`);
      const ramTxt = document.querySelector(`[data-router-ram-txt="${r.id}"]`);
      const ramBar = document.querySelector(`[data-router-ram-bar="${r.id}"]`);
      const rxTxt = document.querySelector(`[data-router-rx="${r.id}"]`);
      const txTxt = document.querySelector(`[data-router-tx="${r.id}"]`);
      const sessTxt = document.querySelector(`[data-router-sess="${r.id}"]`);
      if (cpuTxt) cpuTxt.textContent = `${r.cpu_load}%`;
      if (cpuBar) {
        cpuBar.style.width = `${r.cpu_load}%`;
        cpuBar.style.background = Number(r.cpu_load) > 75 ? 'var(--rose)' : 'var(--accent)';
      }
      if (ramTxt) ramTxt.textContent = `${r.ram_usage}%`;
      if (ramBar) ramBar.style.width = `${r.ram_usage}%`;
      if (rxTxt) rxTxt.textContent = `↓ ${r.rx_mbps} Mbps`;
      if (txTxt) txTxt.textContent = `↑ ${r.tx_mbps} Mbps`;
      if (sessTxt) sessTxt.textContent = `${Number(r.active_sessions || 0)} Online`;
    });

    const liveCanvas = document.getElementById('liveTrafficCanvas');
    if (liveCanvas && window.NexaCharts) {
      window.NexaCharts.renderLiveTrafficChart(liveCanvas, state.rxSeries, state.txSeries, 210);
    }
  }

  function startLiveTicker() {
    if (state.telemetryTimer) clearInterval(state.telemetryTimer);
    state.telemetryTimer = setInterval(async () => {
      if (!state.user || document.hidden) return;

      // Keep topbar pill anchored to real base telemetry (no runaway random drift)
      if (!state.nocHasSim || state.nocBaseRx <= 0) {
        const lbl = document.getElementById('liveThroughputText');
        if (lbl && state.telemetryPopKey !== '__init__') {
          lbl.textContent = formatThroughputPill(state.nocBaseRx);
        }
        return;
      }
      const nextRx = Math.round(Math.max(0, state.nocBaseRx * (0.96 + Math.random() * 0.08)));
      const nextTx = Math.round(Math.max(0, state.nocBaseTx * (0.96 + Math.random() * 0.08)));
      state.rxSeries.push(nextRx);
      state.txSeries.push(nextTx);
      if (state.rxSeries.length > 20) state.rxSeries.shift();
      if (state.txSeries.length > 20) state.txSeries.shift();

      const lbl = document.getElementById('liveThroughputText');
      if (lbl) lbl.textContent = formatThroughputPill(nextRx);
    }, 3200);
  }

  const DEFAULT_NAV_GROUPS = { crm: true, billing: true, hr: true, reseller: false, network: false, master: true, ops: true, saas: true };

  function loadNavGroupState() {
    try {
      const raw = localStorage.getItem('vizbill_nav_groups');
      if (raw) return { ...DEFAULT_NAV_GROUPS, ...JSON.parse(raw) };
    } catch (_) {}
    return { ...DEFAULT_NAV_GROUPS };
  }

  function saveNavGroupState(map) {
    try { localStorage.setItem('vizbill_nav_groups', JSON.stringify(map)); } catch (_) {}
  }

  function applyNavGroupState() {
    const map = loadNavGroupState();
    document.querySelectorAll('.nav-group[data-group]').forEach(grp => {
      const id = grp.getAttribute('data-group');
      const isOpen = map[id] !== false;
      grp.classList.toggle('collapsed', !isOpen);
      const hasActive = !!grp.querySelector('.nav-item.active');
      grp.classList.toggle('has-active', hasActive);
    });
  }

  function toggleNavGroup(groupId) {
    const map = loadNavGroupState();
    const grp = document.querySelector(`.nav-group[data-group="${groupId}"]`);
    if (!grp) return;
    const willOpen = grp.classList.contains('collapsed');
    grp.classList.toggle('collapsed', !willOpen);
    map[groupId] = willOpen;
    saveNavGroupState(map);
  }

  function toggleAllNavGroups() {
    const groups = [...document.querySelectorAll('.nav-group[data-group]')];
    const anyCollapsed = groups.some(g => g.classList.contains('collapsed'));
    const map = loadNavGroupState();
    groups.forEach(g => {
      g.classList.toggle('collapsed', !anyCollapsed);
      map[g.getAttribute('data-group')] = anyCollapsed;
    });
    saveNavGroupState(map);
  }

  const NETWORK_SUBMENU_ROUTES = ['ftth', 'radar_tikor'];

  function applySubmenuState(wrapId, storageKey, isActive) {
    const wrap = document.getElementById(wrapId);
    if (!wrap) return;
    let isOpen = false;
    try {
      const saved = localStorage.getItem(storageKey);
      if (saved !== null) isOpen = saved === '1';
    } catch (_) {}
    wrap.classList.toggle('open', isOpen || isActive);
    wrap.classList.toggle('has-active', isActive);
  }

  function toggleSubmenu(wrapId, storageKey, isActive, defaultRouteFn) {
    const wrap = document.getElementById(wrapId);
    if (!wrap) return;
    if (!isActive) {
      wrap.classList.add('open');
      try { localStorage.setItem(storageKey, '1'); } catch (_) {}
      navigate(defaultRouteFn());
      return;
    }
    const willOpen = !wrap.classList.contains('open');
    wrap.classList.toggle('open', willOpen);
    try { localStorage.setItem(storageKey, willOpen ? '1' : '0'); } catch (_) {}
  }

  function applyBookingSubmenuState() {
    applySubmenuState('bookingSubmenuWrap', 'vizbill_booking_submenu_open', String(state.route || '').startsWith('bookings'));
  }

  function toggleBookingSubmenu() {
    toggleSubmenu(
      'bookingSubmenuWrap',
      'vizbill_booking_submenu_open',
      String(state.route || '').startsWith('bookings'),
      () => state.lastBookingRoute || 'bookings_all'
    );
  }

  function applyNetworkSubmenuState() {
    applySubmenuState('networkSubmenuWrap', 'vizbill_network_submenu_open', NETWORK_SUBMENU_ROUTES.includes(String(state.route || '')));
  }

  function toggleNetworkSubmenu() {
    toggleNavGroup('network');
  }

  function resolveSidebarRoute(route) {
    if (route === 'bookings_activated') return 'bookings_ready';
    if (['network_hub', 'noc'].includes(route)) return 'radius';
    if (['radius', 'routers', 'radius_online', 'radius_logs', 'olt_remote', 'ftth_maps', 'ftth', 'radar_tikor'].includes(route)) return route;
    if (['intelligence', 'whatsapp', 'migration'].includes(route)) return 'settings';
    if (route === 'incentives_deductions') return 'incentives';
    if (['payroll', 'incentives', 'incentive_categories', 'payroll_settings'].includes(route)) return route;
    if (route === 'system_hub') return (state.lastSystemRoute && ['settings', 'saas_manager'].includes(state.lastSystemRoute)) ? state.lastSystemRoute : 'settings';
    if (route === 'saas_calculator') return 'saas_manager';
    if (['settings', 'saas_manager'].includes(route)) return route;
    const hubMapping = ROUTE_TO_HUB[route] || null;
    return hubMapping ? hubMapping[0] : route;
  }

  function filterSidebarMenu(query) {
    const q = String(query || '').trim().toLowerCase();
    const items = document.querySelectorAll('#sidebarNav .nav-item[data-route]');
    const submenus = [
      { wrap: document.getElementById('bookingSubmenuWrap'), trig: document.getElementById('bookingSubmenuToggle'), apply: applyBookingSubmenuState },
      { wrap: document.getElementById('networkSubmenuWrap'), trig: document.getElementById('networkSubmenuToggle'), apply: applyNetworkSubmenuState },
    ];
    if (!q) {
      applyRoleSidebarAccess();
      submenus.forEach(s => s.apply());
      applyNavGroupState();
      return true;
    }
    const trigMatches = new Map();
    submenus.forEach(s => {
      const m = Boolean(s.trig && ((s.trig.textContent || '').toLowerCase().includes(q) || (s.trig.getAttribute('data-search') || '').toLowerCase().includes(q)));
      trigMatches.set(s.wrap, m);
    });
    items.forEach(btn => {
      if (btn.dataset.rbacDenied === '1') {
        btn.style.display = 'none';
        return;
      }
      const text = (btn.textContent || '').toLowerCase();
      const kw = (btn.getAttribute('data-search') || '').toLowerCase();
      const parentSub = btn.classList.contains('nav-subitem') ? btn.closest('.nav-submenu') : null;
      const tMatch = parentSub ? Boolean(trigMatches.get(parentSub)) : false;
      btn.style.display = (text.includes(q) || kw.includes(q) || tMatch) ? '' : 'none';
    });
    submenus.forEach(s => {
      if (!s.wrap) return;
      const anySubVisible = [...s.wrap.querySelectorAll('.nav-subitem')].some(b => b.style.display !== 'none');
      const show = anySubVisible || Boolean(trigMatches.get(s.wrap));
      s.wrap.style.display = show ? '' : 'none';
      if (s.trig) s.trig.style.display = s.wrap.style.display;
      if (show) s.wrap.classList.add('open');
    });
    document.querySelectorAll('#sidebarNav .nav-group').forEach(grp => {
      const visible = [...grp.querySelectorAll('.nav-item[data-route]')].some(b => b.style.display !== 'none');
      grp.style.display = visible ? '' : 'none';
      if (visible) grp.classList.remove('collapsed');
    });
    return [...items].some(btn => btn.style.display !== 'none');
  }

  const ROUTE_TO_HUB = {
    vouchers:             ['voucher_hub',          'vouchers'],
    voucher_monitor:      ['voucher_hub',          'voucher_monitor'],
    voucher_sales:        ['voucher_hub',          'voucher_sales'],
    voucher_expired:      ['voucher_hub',          'voucher_expired'],
    free_vouchers:        ['voucher_hub',          'free_vouchers'],
    reseller_partners:    ['mitra_hub',            'reseller_partners'],
    biller_master:        ['mitra_hub',            'biller_master'],
    reseller_topups:      ['mitra_hub',            'reseller_topups'],
    reseller_billing:     ['reseller_billing_hub', 'reseller_billing'],
    reseller_settlements: ['reseller_billing_hub', 'reseller_settlements'],
    voucher_finance:      ['reseller_billing_hub', 'voucher_finance'],
    master_data:   ['master_hub',  'master_data'],
    packages:      ['master_hub',  'packages'],
    system_guide: ['reseller_billing_hub', 'voucher_finance'],
  };

  let navigationRevision = 0;

  function showViewLoading(host, message) {
    host.innerHTML = `<div class="view-loading" role="status"><p>${esc(message)}</p><span aria-hidden="true"></span><span aria-hidden="true"></span><span aria-hidden="true"></span></div>`;
  }

  function markCurrent(button, active) {
    button.classList.toggle('active', active);
    if (active) button.setAttribute('aria-current', 'page');
    else button.removeAttribute('aria-current');
  }

  const ROUTE_STORAGE_KEY = 'vizbill_active_route';
  const SIDEBAR_SCROLL_KEY = 'vizbill_sidebar_scroll';

  function syncSidebarFocusAndScroll({ restoreSaved = false } = {}) {
    document.querySelectorAll('.nav-group[data-group]').forEach(grp => {
      const hasActive = !!grp.querySelector('.nav-item.active');
      grp.classList.toggle('has-active', hasActive);
      if (hasActive && grp.classList.contains('collapsed')) {
        grp.classList.remove('collapsed');
        const map = loadNavGroupState();
        map[grp.getAttribute('data-group')] = true;
        saveNavGroupState(map);
      }
    });
    const nav = document.getElementById('sidebarNav');
    if (!nav) return;
    const applyScroll = () => {
      if (restoreSaved) {
        try {
          const savedScroll = Number(sessionStorage.getItem(SIDEBAR_SCROLL_KEY) || 0);
          if (savedScroll > 0) nav.scrollTop = savedScroll;
        } catch (_) {}
      }
      const activeBtn = nav.querySelector('.nav-item.active');
      if (activeBtn && nav.clientHeight > 0) {
        const nRect = nav.getBoundingClientRect();
        const bRect = activeBtn.getBoundingClientRect();
        if (bRect.height > 0 && (bRect.top < nRect.top + 8 || bRect.bottom > nRect.bottom - 8)) {
          nav.scrollTop += (bRect.top - nRect.top) - (nav.clientHeight / 2) + (bRect.height / 2);
        }
      }
      try { sessionStorage.setItem(SIDEBAR_SCROLL_KEY, String(Math.round(nav.scrollTop))); } catch (_) {}
    };
    applyScroll();
    requestAnimationFrame(applyScroll);
  }

  function parseRouteFromHash() {
    const raw = String(window.location.hash || '').replace(/^#\/?/, '').trim();
    if (!raw) return '';
    return Object.prototype.hasOwnProperty.call(ROUTE_META, raw) ? raw : '';
  }

  function getSavedRoute() {
    const fromHash = parseRouteFromHash();
    if (fromHash) return fromHash;
    try {
      const saved = sessionStorage.getItem(ROUTE_STORAGE_KEY) || localStorage.getItem(ROUTE_STORAGE_KEY) || '';
      if (saved && Object.prototype.hasOwnProperty.call(ROUTE_META, saved)) return saved;
    } catch (_) {}
    return 'dashboard';
  }

  function persistRoute(route) {
    if (!route || !Object.prototype.hasOwnProperty.call(ROUTE_META, route)) return;
    try { sessionStorage.setItem(ROUTE_STORAGE_KEY, route); } catch (_) {}
    try { localStorage.setItem(ROUTE_STORAGE_KEY, route); } catch (_) {}
    const targetHash = '#/' + route;
    if (window.location.hash !== targetHash && window.history && typeof window.history.replaceState === 'function') {
      try {
        window.history.replaceState(null, '', window.location.pathname + window.location.search + targetHash);
      } catch (_) {}
    }
  }

  async function navigate(route) {
    const host = document.getElementById('dashboardMain');
    if (!host || !state.user) return;
    if (window.Views && typeof window.Views.stopRadiusTimers === 'function') {
      window.Views.stopRadiusTimers();
    }
    if (window.Views && typeof window.Views.stopFtthMapLoop === 'function' && route !== 'ftth_maps') {
      window.Views.stopFtthMapLoop();
    }
    const revision = ++navigationRevision;
    if (route === 'bookings') {
      route = state.lastBookingRoute || 'bookings_all';
    }
    if (['network_hub', 'noc'].includes(route)) {
      route = (state.lastNetworkRoute && ['radius', 'routers', 'radius_online', 'radius_logs', 'olt_remote', 'ftth_maps', 'ftth', 'radar_tikor'].includes(state.lastNetworkRoute)) ? state.lastNetworkRoute : 'radius';
    }
    if (['intelligence', 'whatsapp', 'migration'].includes(route)) {
      route = 'settings';
    }
    if (route === 'incentives_deductions') {
      route = 'incentives';
    }
    if (route === 'system_hub') {
      route = (state.lastSystemRoute && ['settings', 'saas_manager'].includes(state.lastSystemRoute)) ? state.lastSystemRoute : 'settings';
    }
    const hubMapping = ROUTE_TO_HUB[route] || null;
    const isDirectHub = ['voucher_hub', 'mitra_hub', 'reseller_billing_hub', 'master_hub'].includes(route);
    let effectiveRoute = route;
    if (isDirectHub && window.Views && typeof window.Views.getActiveHubTab === 'function') {
      const remembered = window.Views.getActiveHubTab(route);
      if (remembered) effectiveRoute = remembered;
    }
    const sidebarRoute = resolveSidebarRoute(effectiveRoute);
    if (!canAccessRoute(effectiveRoute) && effectiveRoute !== 'dashboard') {
      toast('Menu tersebut tidak termasuk dalam hak akses Role Anda.', 'warning');
      return navigate('dashboard');
    }

    const changedRoute = state.route !== effectiveRoute;
    state.route = effectiveRoute;
    if (effectiveRoute.startsWith('bookings_')) {
      state.lastBookingRoute = effectiveRoute;
    } else if (['radius', 'routers', 'radius_online', 'radius_logs', 'olt_remote', 'ftth_maps', 'ftth', 'radar_tikor'].includes(sidebarRoute)) {
      state.lastNetworkRoute = sidebarRoute;
    } else if (['settings', 'saas_manager'].includes(sidebarRoute)) {
      state.lastSystemRoute = sidebarRoute;
    }
    persistRoute(effectiveRoute);
    document.querySelectorAll('.nav-item[data-route]').forEach(btn => {
      markCurrent(btn, btn.getAttribute('data-route') === sidebarRoute);
    });
    applyBookingSubmenuState();
    applyNetworkSubmenuState();
    syncSidebarFocusAndScroll({ restoreSaved: false });
    setSidebarOpen(false);
    document.querySelectorAll('#mobileBottomNav .mbn-item[data-route]').forEach(btn => {
      const r = btn.getAttribute('data-route');
      const match = r === sidebarRoute || (r === 'bookings_all' && String(sidebarRoute).startsWith('bookings'));
      markCurrent(btn, match);
    });

    const [title, sub] = ROUTE_META[effectiveRoute] || ROUTE_META[route] || ['VizBill', ''];
    document.getElementById('pageTitle').textContent = title;
    document.getElementById('pageSubtitle').textContent = sub;

    const hubKey = hubMapping ? hubMapping[0] : (isDirectHub ? route : null);
    let container = document.getElementById('viewContainer');
    const keepHubShell = hubKey && host.getAttribute('aria-busy') !== 'true'
      && container?.querySelector(`.hub-shell[data-hub="${hubKey}"]`);
    if (!keepHubShell) {
      // An older request can only finish rendering into its detached container.
      container = document.createElement('div');
      container.id = 'viewContainer';
      showViewLoading(container, `Memuat ${title}…`);
      host.replaceChildren(container);
    }
    host.setAttribute('aria-busy', 'true');
    if (changedRoute) window.scrollTo(0, 0);

    try {
      if (hubKey) {
        if (window.Views && typeof window.Views.ensureRoute === 'function') {
          await window.Views.ensureRoute(hubKey);
        }
        if (revision !== navigationRevision || !container.isConnected) return;
        if (window.Views && typeof window.Views[hubKey] === 'function') {
          const activeSub = hubMapping ? hubMapping[1] : null;
          if (!hubMapping && typeof window.Views.getActiveHubTab === 'function') {
            const remembered = window.Views.getActiveHubTab(hubKey);
            if (remembered) {
              state.route = remembered;
              persistRoute(remembered);
              const sbAfter = resolveSidebarRoute(remembered);
              document.querySelectorAll('.nav-item[data-route]').forEach(btn => {
                markCurrent(btn, btn.getAttribute('data-route') === sbAfter);
              });
              applyNetworkSubmenuState();
              const [subTitle, subDesc] = ROUTE_META[remembered] || [title, sub];
              document.getElementById('pageTitle').textContent = subTitle;
              document.getElementById('pageSubtitle').textContent = subDesc;
            }
          }
          await window.Views[hubKey](container, activeSub);
        } else {
          container.innerHTML = `<div class="card">Modul tidak ditemukan.</div>`;
        }
        return;
      }

      if (window.Views && typeof window.Views.ensureRoute === 'function') {
        await window.Views.ensureRoute(route);
      }
      if (revision !== navigationRevision || !container.isConnected) return;
      if (window.Views && typeof window.Views[route] === 'function') {
        await window.Views[route](container);
      } else {
        container.innerHTML = `<div class="card">Modul tidak ditemukan.</div>`;
      }
    } catch (err) {
      if (revision !== navigationRevision || !container.isConnected) return;
      container.innerHTML = `<div class="card view-error" role="alert"><b>Gagal memuat data</b><p>${esc(err.message)}</p><button class="btn btn-ghost" type="button">Coba lagi</button></div>`;
      container.querySelector('button').addEventListener('click', () => navigate(route), { once: true });
    } finally {
      if (revision === navigationRevision) host.setAttribute('aria-busy', 'false');
    }
  }

  let logoutPending = false;
  async function logout() {
    if (logoutPending) return;
    logoutPending = true;
    try {
      const res = await api('auth_logout', { method: 'POST' });
      try { sessionStorage.removeItem(ROUTE_STORAGE_KEY); } catch (_) {}
      try { localStorage.removeItem(ROUTE_STORAGE_KEY); } catch (_) {}
      try { sessionStorage.removeItem(SIDEBAR_SCROLL_KEY); } catch (_) {}
      try { sessionStorage.removeItem('vizbill_hub_tabs'); } catch (_) {}
      try { sessionStorage.removeItem('vizbill_md_tab'); } catch (_) {}
    try { sessionStorage.removeItem('vizbill_pg_tab'); } catch (_) {}
      if (res?.data?.cleared_preview || state.tenantInfo?.is_preview) {
        window.location.replace(new URL('?tenant=default', window.location.href).toString());
        return;
      }
      if (window.history && typeof window.history.replaceState === 'function') {
        try {
          window.history.replaceState(null, '', window.location.pathname + window.location.search);
        } catch (_) {}
      }
      showAuthOverlay();
      toast('Anda telah keluar dari sesi.', 'info');
    } catch (error) {
      toast(`Gagal keluar. ${error.message}`, 'warning');
    } finally {
      logoutPending = false;
    }
  }

  async function openWorkspace(signal) {
    const initialNavigation = navigationRevision;
    showAppShell();
    if (state.tenantInfo?.suspended) {
      toast(state.tenantInfo.suspend_reason || 'Masa sewa berakhir. Perpanjang paket untuk mengaktifkan kembali.', 'warning');
      await navigate('saas_manager');
      return;
    }
    const targetRoute = getSavedRoute();
    const [tTitle, tSub] = ROUTE_META[targetRoute] || ['VizBill', ''];
    const ptEl = document.getElementById('pageTitle');
    const psEl = document.getElementById('pageSubtitle');
    if (ptEl) ptEl.textContent = tTitle;
    if (psEl) psEl.textContent = tSub;
    const sidebarRoute = resolveSidebarRoute(targetRoute);
    document.querySelectorAll('.nav-item[data-route]').forEach(btn => {
      markCurrent(btn, btn.getAttribute('data-route') === sidebarRoute);
    });
    applyBookingSubmenuState();
    applyNetworkSubmenuState();
    syncSidebarFocusAndScroll({ restoreSaved: true });
    const host = document.getElementById('dashboardMain');
    if (host) showViewLoading(host, `Memuat ${tTitle}…`);

    await prefetchReferenceData();
    if (signal.aborted) return;
    refreshNavBadges().catch(() => {});
    if (!signal.aborted && initialNavigation === navigationRevision) await navigate(targetRoute);
  }

  async function login(credentials, signal) {
    const response = await api('auth_login', { method: 'POST', body: credentials, signal });
    if (signal.aborted) return;
    state.user = response.data;
    toast(`Selamat datang kembali, ${state.user.full_name}!`, 'success');
    await openWorkspace(signal);
  }

  async function boot(signal, initialAuth = null) {
    setTheme('light', { persist: true });
    applySidebarTheme();
    setupPwa(signal);
    signal.addEventListener('abort', () => {
      navigationRevision++;
      clearInterval(state.telemetryTimer);
    }, { once: true });

    document.querySelectorAll('.nav-item[data-route]').forEach(btn => {
      btn.addEventListener('click', () => navigate(btn.getAttribute('data-route')), { signal });
    });
    const sidebarNavEl = document.getElementById('sidebarNav');
    if (sidebarNavEl) {
      sidebarNavEl.addEventListener('scroll', () => {
        try { sessionStorage.setItem(SIDEBAR_SCROLL_KEY, String(Math.round(sidebarNavEl.scrollTop))); } catch (_) {}
      }, { signal, passive: true });
    }
    applyNavGroupState();
    applyBookingSubmenuState();
    applyNetworkSubmenuState();

    // Double-submit burst shield & network status guards
    const _formLastSubmit = new WeakMap();
    document.addEventListener('submit', (e) => {
      const form = e.target;
      if (!(form instanceof HTMLFormElement) || form.id === 'loginForm') return;
      const nowTs = Date.now();
      const prevTs = _formLastSubmit.get(form) || 0;
      if (nowTs - prevTs < 750) {
        e.preventDefault();
        e.stopImmediatePropagation();
        return;
      }
      _formLastSubmit.set(form, nowTs);
    }, { capture: true, signal });
    window.addEventListener('offline', () => toast('Koneksi internet terputus.', 'warning'), { signal });
    window.addEventListener('online', () => toast('Koneksi internet tersambung kembali.', 'success'), { signal });
    window.addEventListener('unhandledrejection', (ev) => {
      if (ev?.reason?.name === 'AbortError') ev.preventDefault();
    }, { signal });

    // Global Escape key closes active modal or drawer cleanly
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        if (document.getElementById('activeModalBackdrop')) closeModal();
        else if (document.getElementById('activeDrawerBackdrop')) closeDrawer();
        else if (document.getElementById('sidebar')?.classList.contains('open')) setSidebarOpen(false);
      }
    }, { signal });
    window.addEventListener('hashchange', () => {
      if (!state.user) return;
      const h = parseRouteFromHash();
      if (h && h !== state.route) navigate(h);
    }, { signal });
    window.addEventListener('pageshow', (e) => {
      if (e.persisted && state.user) {
        api('auth_me', { signal }).then(r => {
          if (!r || !r.data || !r.data.authenticated) showAuthOverlay();
        }).catch(() => {});
      }
    }, { signal });

    try {
      const preAuth = (initialAuth && typeof initialAuth === 'object' && 'authenticated' in initialAuth)
        ? initialAuth
        : null;
      const me = preAuth ? { data: preAuth } : await api('auth_me', { signal });
      if (signal.aborted) return;
      state.ispName = me.data.isp_name || state.ispName;
      state.dbDriver = me.data.db_driver || state.dbDriver;
      if (me.data.branding) applyBranding(me.data.branding);
      state.tenantInfo = {
        slug: me.data.tenant_slug || 'default',
        is_landlord: me.data.is_landlord !== false,
        is_preview: !!me.data.tenant_preview,
        suspended: !!me.data.tenant_suspended,
        suspend_reason: me.data.tenant_suspend_reason || '',
        subscription: me.data.subscription || null,
      };
      const tBadge = document.getElementById('tenantSubBadge');
      if (tBadge) {
        if (!state.tenantInfo.is_landlord && state.tenantInfo.slug !== 'default') {
          const sub = state.tenantInfo.subscription || {};
          tBadge.style.display = 'inline-flex';
          tBadge.textContent = `🏢 ${sub.slug || state.tenantInfo.slug} (${sub.plan_name || 'SaaS'} • s/d ${sub.expires_at || '-'})`;
        } else {
          tBadge.style.display = 'none';
        }
      }
      if (me.data.authenticated && me.data.user) {
        state.user = me.data.user;
        await openWorkspace(signal);
      } else {
        showAuthOverlay();
      }
    } catch (_) {
      if (!signal.aborted) showAuthOverlay();
    }
  }

  return {
    boot,
    login,
    state,
    api,
    uploadFile,
    applyBranding,
    adaptLogoContrast,
    renderBrandMarkHtml,
    fmtRp,
    esc,
    escJs,
    statusBadge,
    opticalBadge,
    toast,
    openModal,
    closeModal,
    openDrawer,
    closeDrawer,
    toggleSidebar,
    installPwa,
    applySidebarTheme,
    toggleSidebarTheme,
    toggleNavGroup,
    toggleAllNavGroups,
    toggleBookingSubmenu,
    toggleNetworkSubmenu,
    filterSidebarMenu,
    THEMES,
    setTheme,
    toggleTheme,
    openThemePicker,
    saveThemeAsCompanyDefault,
    navigate,
    canAccessRoute,
    canViewMoney,
    applyRoleSidebarAccess,
    refreshRolePermissions,
    renderTenantBillingAlert,
    dismissTenantBillingAlert,
    payTenantSubscription,
    refreshTenantBillingBanner,
    logout,
    prefetchReferenceData,
    setGlobalPop,
    syncTelemetrySnapshot,
    syncNavBadges,
    refreshNavBadges,
  };
})();
