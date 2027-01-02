import { Head } from '@inertiajs/react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import LoginScreen from '../Components/LoginScreen';

const defaultFavicon = "data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'><rect width='64' height='64' rx='16' fill='%230ea5a4'/><text x='50%25' y='54%25' dominant-baseline='middle' text-anchor='middle' font-family='Arial' font-size='34' font-weight='800' fill='%23ffffff'>V</text></svg>";

function MenuSearch() {
    const [query, setQuery] = useState('');
    const [hasResults, setHasResults] = useState(true);
    const input = useRef(null);

    function search(value) {
        setQuery(value);
        setHasResults(window.App.filterSidebarMenu(value));
    }

    function clear() {
        search('');
        input.current.focus();
    }

    return (
        <div role="search" aria-label="Cari menu dashboard">
            <div className="sidebar-search-wrap">
                <div className="sidebar-search-box">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input ref={input} id="sidebarSearchInput" type="search" aria-label="Cari menu" placeholder="Cari menu…" value={query} autoComplete="off"
                        onChange={event => search(event.target.value)} onKeyDown={event => {
                            if (event.key === 'Escape' && query) {
                                event.stopPropagation();
                                clear();
                            }
                        }} />
                    {query && <button className="sidebar-search-clear" type="button" onClick={clear} aria-label="Hapus pencarian">×</button>}
                </div>
                <button id="sidebarExpandToggleBtn" type="button" className="sidebar-collapse-all-btn" onClick={() => window.App.toggleAllNavGroups()}
                    aria-label="Buka atau tutup semua grup menu" title="Buka atau tutup semua grup menu">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="m7 8 5-5 5 5M7 16l5 5 5-5"/></svg>
                </button>
            </div>
            {!hasResults && <p className="sidebar-search-empty" role="status">Tidak ada menu yang cocok.</p>}
        </div>
    );
}

export default function Dashboard({ basePath, title, faviconUrl, authBrand, sidebarBrand, initialAuth = null }) {
    const [status, setStatus] = useState('starting');
    const [authPhase, setAuthPhase] = useState(() => (
        initialAuth ? (initialAuth.authenticated && initialAuth.user ? 'authenticated' : 'guest') : 'checking'
    ));
    const lifecycle = useRef(null);
    const initialUser = initialAuth?.authenticated ? initialAuth.user : null;
    const initialName = initialUser?.full_name || 'Admin';
    const initialRole = initialUser?.role || 'SUPERADMIN';
    const initialAvatar = (initialName.trim()[0] || 'A').toUpperCase();
    const initialDbDriver = initialAuth?.db_driver || 'DB';

    useLayoutEffect(() => {
        try {
            const hashR = String(window.location.hash || '').replace(/^#\/?/, '').trim();
            const savedR = hashR || sessionStorage.getItem('vizbill_active_route') || localStorage.getItem('vizbill_active_route') || 'dashboard';
            const hubMap = {
                vouchers: 'voucher_hub', voucher_monitor: 'voucher_hub', voucher_sales: 'voucher_hub', voucher_expired: 'voucher_hub', free_vouchers: 'voucher_hub',
                reseller_partners: 'mitra_hub', biller_master: 'mitra_hub', reseller_topups: 'mitra_hub',
                reseller_billing: 'reseller_billing_hub', reseller_settlements: 'reseller_billing_hub', voucher_finance: 'reseller_billing_hub',
                  network_hub: 'radius', noc: 'radius',
                  intelligence: 'settings', whatsapp: 'settings', migration: 'settings',
                  incentives_deductions: 'incentives',
                master_data: 'master_hub', packages: 'master_hub',
                saas_calculator: 'saas_manager', system_guide: 'reseller_billing_hub',
            };
            let sbR = hubMap[savedR] || (savedR === 'bookings_activated' ? 'bookings_ready' : savedR);
            if (sbR === 'network_hub' || sbR === 'system_hub') {
                try {
                    const storedTabs = JSON.parse(sessionStorage.getItem('vizbill_hub_tabs') || '{}');
                    if (sbR === 'network_hub') {
                        sbR = ['radius', 'routers', 'radius_online', 'radius_logs', 'olt_remote', 'ftth_maps', 'ftth', 'radar_tikor'].includes(storedTabs.network_hub) ? storedTabs.network_hub : 'radius';
                    } else {
                        sbR = ['settings', 'saas_manager'].includes(storedTabs.system_hub) ? storedTabs.system_hub : 'settings';
                    }
                } catch (_) {
                    sbR = sbR === 'network_hub' ? 'radius' : 'settings';
                }
            }
            const nav = document.getElementById('sidebarNav');
            if (nav) {
                const btns = nav.querySelectorAll('.nav-item[data-route]');
                let targetBtn = null;
                btns.forEach(b => {
                    const hit = b.getAttribute('data-route') === sbR;
                    b.classList.toggle('active', hit);
                    if (hit) targetBtn = b;
                });
                if (!targetBtn) {
                    const fb = nav.querySelector('.nav-item[data-route="dashboard"]');
                    if (fb) { fb.classList.add('active'); targetBtn = fb; }
                }
                const subWrap = targetBtn ? targetBtn.closest('.nav-submenu') : null;
                if (subWrap) { subWrap.classList.add('open'); subWrap.classList.add('has-active'); }
                const grp = targetBtn ? targetBtn.closest('.nav-group') : null;
                if (grp) { grp.classList.remove('collapsed'); grp.classList.add('has-active'); }
                const st = Number(sessionStorage.getItem('vizbill_sidebar_scroll') || 0);
                if (st > 0) nav.scrollTop = st;
                else if (targetBtn && sbR !== 'dashboard' && typeof targetBtn.scrollIntoView === 'function') {
                    targetBtn.scrollIntoView({ block: 'center', behavior: 'instant' });
                }
            }
        } catch (_) {}
    }, []);

    useEffect(() => {
        const runtime = new AbortController();
        lifecycle.current = runtime;
        setStatus('starting');
        const assets = basePath + '/assets/js';

        const handleAuthState = (event) => {
            setAuthPhase(event?.detail?.authenticated ? 'authenticated' : 'guest');
        };
        window.addEventListener('exradius:auth-state', handleAuthState, { signal: runtime.signal });

        async function startDashboard() {
            await Promise.all([
                import(/* @vite-ignore */ assets + '/charts.js?v=12.71'),
                import(/* @vite-ignore */ assets + '/app.js?v=12.71'),
            ]);
            if (runtime.signal.aborted) return;
            await import(/* @vite-ignore */ assets + '/views.js?v=12.71.4');

            if (!runtime.signal.aborted) {
                await window.App.boot(runtime.signal, initialAuth);
                if (!runtime.signal.aborted) setStatus('ready');
            }
        }

        startDashboard().catch(error => {
            if (runtime.signal.aborted) return;
            setStatus('failed');
            setAuthPhase(prev => (prev === 'checking' ? 'guest' : prev));
            console.error(error);
            const host = document.getElementById('dashboardMain');
            if (host) {
                const safeMsg = String(error?.message || error || 'Gagal memuat modul dashboard').replace(/[<>]/g, '');
                host.innerHTML = `<div class="card view-error" role="alert" style="max-width:520px;margin:40px auto;text-align:center;"><b>Gagal memuat aplikasi</b><p style="margin:8px 0 14px;">${safeMsg}</p><button class="btn btn-primary btn-sm" type="button" onclick="window.location.reload()">Muat Ulang Halaman</button></div>`;
            }
        });

        return () => runtime.abort();
    }, [basePath, initialAuth]);

    return (
        <>
            <Head title={title}>
                <link head-key="app-favicon" id="appFavicon" rel="icon" href={faviconUrl || defaultFavicon} />
            </Head>
            <LoginScreen authBrand={authBrand} basePath={basePath} hidden={authPhase !== 'guest'}
                tenantSlug={initialAuth?.tenant_slug || 'default'} ispName={initialAuth?.isp_name || 'VizBill'} isLandlord={initialAuth?.is_landlord !== false}
                status={status} onLogin={credentials => window.App.login(credentials, lifecycle.current.signal)} />

            {/* MAIN APP SHELL */}
            <div id="appShell" className="app-shell" style={{ display: authPhase === 'authenticated' ? 'flex' : 'none' }}>
              <div id="sidebarBackdrop" className="sidebar-backdrop" onClick={() => window.App.toggleSidebar()}></div>
              <aside id="sidebar" className="sidebar sidebar-dark">
                <div className="sidebar-header">
                  <div id="sidebarBrandMark" className="brand-mark" dangerouslySetInnerHTML={{ __html: sidebarBrand }} />
                  <button type="button" className="btn btn-ghost btn-icon mobile-menu-btn" aria-label="Tutup menu" onClick={() => window.App.toggleSidebar()}>×</button>
                </div>

                <div className="sidebar-cta-wrap">
                  <button type="button" className="sidebar-cta-btn" onClick={() => window.Views.openCustomerModal()}>
                    <span className="sidebar-cta-icon" aria-hidden="true">+</span>
                    <span>Tambah Pelanggan</span>
                  </button>
                  <button type="button" id="sidebarTenantPlanCard" className="sidebar-plan-chip" style={{ display: 'none' }} onClick={() => window.App.navigate('saas_manager')} title="Lihat paket langganan & kuota">
                    <span className="spc-dot"></span>
                    <span id="sidebarTenantPlanText" className="spc-text">Paket Aktif</span>
                    <span className="spc-arrow">›</span>
                  </button>
                </div>

                <MenuSearch />

                <nav className="sidebar-nav" id="sidebarNav" aria-label="Navigasi utama">
                  {/* Pinned Primary Dashboard */}
                  <button className="nav-item" data-route="dashboard" data-search="command center dashboard beranda utama">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/></svg>
                    <span className="nav-text">Command Center</span>
                  </button>

                  {/* Group 1: Pelanggan & Layanan */}
                  <div className="nav-group" data-group="crm">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('crm')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span>Pelanggan &amp; Layanan</span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="customers" data-search="pelanggan crm pppoe hotspot static dedicated pelanggan gratis free kompensasi barter lahan odp karyawan csr vip tanpa invoice">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        <span className="nav-text">Pelanggan &amp; CRM</span>
                        <span id="badgeCustTotal" className="nav-pill">0</span>
                      </button>
                      <button className="nav-item" data-route="customer_monitor" data-search="pelanggan online offline pppoe hotspot member sesi radius kick isolir cuti mac coa">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                        <span className="nav-text">Pelanggan Online / Offline</span>
                        <span id="badgeCustomerOnline" className="nav-pill" style={{ display: 'none' }}>0</span>
                      </button>
                      <div className="nav-submenu" id="bookingSubmenuWrap">
                        <button type="button" className="nav-item nav-submenu-trigger" id="bookingSubmenuToggle" onClick={() => window.App.toggleBookingSubmenu()} data-search="booking instalasi aktivasi psb pasang baru survey teknisi odp spk bast">
                          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                          <span className="nav-text">Booking &amp; Instalasi PSB</span>
                          <span id="badgeBookings" className="nav-pill gold" style={{ display: 'none' }}>0</span>
                          <svg className="nav-sub-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div className="nav-submenu-items" id="bookingSubmenuItems">
                          <button className="nav-item nav-subitem" data-route="bookings_all" data-stage="all" data-search="semua booking instalasi psb kanban pipeline">
                            <span className="sub-dot" style={{ background: '#38bdf8' }}></span>
                            <span className="nav-text">Semua Antrean</span>
                            <span id="badgeBkAll" className="nav-pill">0</span>
                          </button>
                          <button className="nav-item nav-subitem" data-route="bookings_booked" data-stage="booked" data-search="1 booking masuk baru psb">
                            <span className="sub-dot" style={{ background: 'var(--amber)' }}></span>
                            <span className="nav-text">1. Booking</span>
                            <span id="badgeBkBooked" className="nav-pill" style={{ display: 'none' }}>0</span>
                          </button>
                          <button className="nav-item nav-subitem" data-route="bookings_scheduled" data-stage="survey_scheduled" data-search="2 terjadwal survey teknisi odp">
                            <span className="sub-dot" style={{ background: '#06b6d4' }}></span>
                            <span className="nav-text">2. Terjadwal</span>
                            <span id="badgeBkScheduled" className="nav-pill" style={{ display: 'none' }}>0</span>
                          </button>
                          <button className="nav-item nav-subitem" data-route="bookings_installing" data-stage="installing" data-search="3 proses instalasi pasang kabel ont">
                            <span className="sub-dot" style={{ background: 'var(--purple)' }}></span>
                            <span className="nav-text">3. Instalasi</span>
                            <span id="badgeBkInstalling" className="nav-pill" style={{ display: 'none' }}>0</span>
                          </button>
                          <button className="nav-item nav-subitem" data-route="bookings_ready" data-stage="ready_group" data-search="4 siap aktivasi aktif online selesai provisioning radius bast">
                            <span className="sub-dot" style={{ background: 'var(--gold)' }}></span>
                            <span className="nav-text">4. Aktivasi &amp; Aktif</span>
                            <span id="badgeBkReady" className="nav-pill gold" style={{ display: 'none' }}>0</span>
                          </button>
                          <button className="nav-item nav-subitem" data-route="bookings_cancelled" data-stage="cancelled" data-search="dibatalkan cancel batal">
                            <span className="sub-dot" style={{ background: 'var(--rose)' }}></span>
                            <span className="nav-text">Dibatalkan</span>
                            <span id="badgeBkCancelled" className="nav-pill danger" style={{ display: 'none' }}>0</span>
                          </button>
                        </div>
                      </div>
                      <button className="nav-item" data-route="tickets" data-search="tiket gangguan sla teknisi helpdesk">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
                        <span className="nav-text">Tiket Gangguan SLA</span>
                        <span id="badgeTickets" className="nav-pill" style={{ display: 'none' }}>0</span>
                      </button>
                    </div>
                  </div>

                  {/* Group 2: Billing & Keuangan */}
                  <div className="nav-group" data-group="billing">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('billing')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span>Billing &amp; Keuangan</span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="invoices" data-search="tagihan invoice auto isolir menunggak janji bayar">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                        <span className="nav-text">Tagihan &amp; Auto-Isolir</span>
                        <span id="badgeOverdue" className="nav-pill danger" style={{ display: 'none' }}>0</span>
                      </button>
                      <button className="nav-item" data-route="customer_billing" data-search="terima setoran penagihan pelanggan tagih lapangan terima uang janji bayar nota pdf">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
                        <span className="nav-text">Terima Setoran</span>
                        <span id="badgeCustomerBilling" className="nav-pill gold" style={{ display: 'none' }}>0</span>
                      </button>
                      <button className="nav-item" data-route="customer_settlements" data-search="validasi setoran pelunasan pelanggan bukti transfer client area kas">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.05"/></svg>
                        <span className="nav-text">Validasi Setoran</span>
                        <span id="badgeCustomerSettlements" className="nav-pill gold" style={{ display: 'none' }}>0</span>
                      </button>
                      <button className="nav-item" data-route="finance" data-search="keuangan laporan buku kas global bank saldo berjalan mutasi debet kredit transfer internal laba rugi pengeluaran">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                        <span className="nav-text">Keuangan &amp; Buku Kas</span>
                      </button>
                      <button className="nav-item" data-route="gateway" data-search="payment gateway qris virtual account tripay midtrans xendit duitku webhook checkout link bayar">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><line x1="6" y1="15" x2="10" y2="15"/></svg>
                        <span className="nav-text">Payment Gateway</span>
                      </button>
                      <button className="nav-item" data-route="tax_report" data-search="laporan pajak ppn keluaran masukan kurang bayar bhp telekomunikasi uso kpu komdigi bakti pnbp simfoni ntpn djp">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M3 3v18h18"/><path d="M7 14l4-4 4 4 6-6"/><path d="M17 8h4v4"/></svg>
                        <span className="nav-text">Laporan PPN, BHP &amp; USO</span>
                      </button>
                      <button className="nav-item" data-route="billing_cycle" data-search="pengaturan invoice siklus penagihan prorata anniversary serentak tanggal terbit jatuh tempo jadwal isolir denda otomatis">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                        <span className="nav-text">Siklus Invoice Otomatis</span>
                      </button>
                    </div>
                  </div>

                  {/* Group 2b: SDM & Penggajian */}
                  <div className="nav-group" data-group="hr">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('hr')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span>SDM &amp; Penggajian</span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="payroll" data-search="gaji insentif bpjs ketenagakerjaan kesehatan slip kasbon pencairan karyawan staf">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/><line x1="12" y1="12" x2="12" y2="12.01"/></svg>
                        <span className="nav-text">Gaji, Insentif &amp; BPJS</span>
                      </button>
                      <button className="nav-item" data-route="incentives" data-search="insentif potongan bonus lembur oncall reward absen kasbon denda otomatis manual">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>
                        <span className="nav-text">Insentif &amp; Potongan</span>
                      </button>
                      <button className="nav-item" data-route="incentive_categories" data-search="master kategori insentif potongan default nominal rekomendasi cepat">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><line x1="12" y1="3" x2="12" y2="21"/><path d="M5 7h14"/><path d="M3 15l3-8 3 8a3 3 0 0 1-6 0z"/><path d="M15 15l3-8 3 8a3 3 0 0 1-6 0z"/></svg>
                        <span className="nav-text">Kategori Insentif &amp; Potongan</span>
                      </button>
                      <button className="nav-item" data-route="payroll_settings" data-search="pengaturan gaji auto transfer flip xendit duitku disbursement cutoff jadwal cair roster absensi">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                        <span className="nav-text">Auto Transfer &amp; Cutoff</span>
                      </button>
                    </div>
                  </div>

                  {/* Group 3: Hotspot & Mitra */}
                  <div className="nav-group" data-group="reseller">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('reseller')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span>Hotspot &amp; Mitra</span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="voucher_hub" data-search="hotspot voucher wifi batch cetak kartu monitor online offline radius kick blokir penjualan kasir pos transfer qris portal">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg>
                        <span className="nav-text">Hotspot &amp; Voucher</span>
                        <span id="badgeHotspotHub" className="nav-pill" style={{ display: 'none' }}>5</span>
                      </button>
                      <button className="nav-item" data-route="mitra_hub" data-search="pendaftaran reseller voucher reseller biller mitra agen master biller pos loket bayar tagihan fee riwayat isi saldo topup deposit mutasi">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                        <span className="nav-text">Mitra, Biller &amp; Saldo</span>
                        <span id="badgeMitraHub" className="nav-pill" style={{ display: 'none' }}>3</span>
                      </button>
                      <button className="nav-item" data-route="reseller_billing_hub" data-search="penagihan reseller pelunasan validasi setoran kasbon konsinyasi keuangan voucher profitabilitas komisi mitra">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><path d="M7 15h3"/></svg>
                        <span className="nav-text">Penagihan &amp; Kas Mitra</span>
                        <span id="badgeResellerFinHub" className="nav-pill" style={{ display: 'none' }}>3</span>
                      </button>
                    </div>
                  </div>

                  {/* Group 4: Jaringan & EXRadius */}
                  <div className="nav-group" data-group="network">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('network')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span>Jaringan &amp; EXRadius</span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="radius" data-search="mikrotik nas exradius script generator multi wan failover vpn coa">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><line x1="9" y1="1" x2="9" y2="4"/><line x1="15" y1="1" x2="15" y2="4"/><line x1="9" y1="20" x2="9" y2="23"/><line x1="15" y1="20" x2="15" y2="23"/></svg>
                        <span className="nav-text">Mikrotik (NAS EXRadius)</span>
                      </button>
                      <button className="nav-item" data-route="routers" data-search="data router mikrotik winbox api port pic failover mirror backup">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="2" y="4" width="20" height="7" rx="2"/><rect x="2" y="13" width="20" height="7" rx="2"/><line x1="6" y1="7.5" x2="6.01" y2="7.5"/><line x1="6" y1="16.5" x2="6.01" y2="16.5"/></svg>
                        <span className="nav-text">Data Router MikroTik</span>
                      </button>
                      <button className="nav-item" data-route="radius_online" data-search="pengguna online exradius pppoe hotspot radacct coa disconnect traffic">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                        <span className="nav-text">Sesi Online (EXRadius)</span>
                      </button>
                      <button className="nav-item" data-route="radius_logs" data-search="log autentikasi radius radpostauth access accept reject password">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                        <span className="nav-text">Log Autentikasi</span>
                      </button>
                      <button className="nav-item" data-route="olt_remote" data-search="remote olt hioso hisfocus vsol hsgq zte cdata global epon gpon snmp telnet ssh nat vpn mikrotik">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="2" y="3" width="20" height="6" rx="2"/><rect x="2" y="15" width="20" height="6" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/><path d="M12 9v6"/></svg>
                        <span className="nav-text">Remote OLT Multi-Brand</span>
                      </button>
                      <button className="nav-item" data-route="ftth_maps" data-search="peta topologi ftth maps pop olt odp pelanggan kabel fiber optik">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="4.5" r="2.2"/><circle cx="5.5" cy="12" r="2.2"/><circle cx="18.5" cy="12" r="2.2"/><circle cx="12" cy="19.5" r="2.2"/><path d="M10.4 6.1L7.1 10.4M13.6 6.1l3.3 4.3M7.1 13.6l3.3 4.3M16.9 13.6l-3.3 4.3"/></svg>
                        <span className="nav-text">Peta Topologi FTTH</span>
                      </button>
                      <button className="nav-item" data-route="ftth" data-search="data jaringan odp peta ftth olt socket port fisik vlan redaman optik">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="5" r="2.5"/><circle cx="6" cy="18" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="M12 7.5V12l-6 3.5M12 12l6 3.5"/></svg>
                        <span className="nav-text">Data Jaringan ODP</span>
                      </button>
                      <button className="nav-item" data-route="radar_tikor" data-search="radar tikor terdekat gps peta koordinat odp pelanggan belum bayar menunggak maps lokasi">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><polygon points="3 6 9 3 15 6 21 3 21 18 15 21 9 18 3 21"/><line x1="9" y1="3" x2="9" y2="18"/><line x1="15" y1="6" x2="15" y2="21"/></svg>
                        <span className="nav-text">Radar Tikor &amp; Terdekat</span>
                      </button>
                    </div>
                  </div>

                  {/* Group 5: Cabang & Master */}
                  <div className="nav-group" data-group="master">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('master')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span>Cabang &amp; Master</span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="pops" data-search="manajemen pop cabang lokasi kota backbone mrr omzet laba cabang fokus pop">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                        <span className="nav-text">Manajemen POP / Cabang</span>
                      </button>
                      <button className="nav-item" data-route="master_hub" data-search="master data wilayah area desa ont cpe stok cabutan paket internet bandwidth speed profil">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M4 6h16M4 12h16M4 18h7"/><circle cx="17" cy="18" r="3"/></svg>
                        <span className="nav-text">Master Data &amp; Paket</span>
                      </button>
                    </div>
                  </div>

                  {/* Group 6: Pengaturan Sistem */}
                  <div className="nav-group" data-group="ops">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('ops')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span>Pengaturan Sistem</span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="settings" data-search="pengaturan audit logo branding profil perusahaan npwp bank ppn staff role user">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                        <span className="nav-text">Pengaturan, Staff &amp; Audit</span>
                      </button>
                    </div>
                  </div>

                  {/* Group 7: Platform SaaS / Langganan Penyewa */}
                  <div className="nav-group" data-group="saas">
                    <button type="button" className="nav-group-toggle" onClick={() => window.App.toggleNavGroup('saas')}>
                      <span className="nav-group-title"><span className="nav-group-dot"></span><span id="saasGroupTitleText">Platform SaaS</span></span>
                      <svg className="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div className="nav-group-items">
                      <button className="nav-item" data-route="saas_manager" id="saasManagerNavItem" data-search="sewa saas tenant penyewa langganan paket kuota tagihan siklus penagihan payment gateway domain subdomain kalkulator modal margin bep">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                        <span className="nav-text" id="saasManagerNavText">Sewa SaaS &amp; Tenant</span>
                        <span className="nav-pill" id="saasManagerNavPill">SAAS</span>
                      </button>
                    </div>
                  </div>

                  {/* Compact Portal Shortcuts */}
                  <div className="portal-links-wrap" id="sidebarPortalsWrap">
                    <div className="portal-links-title">Portal Layanan</div>
                    <div className="portal-links-grid">
                      <a className="portal-link-pill" href="portal.php" target="_blank" rel="noopener" title="Buka Portal Pelanggan">Pelanggan <span aria-hidden="true">↗</span></a>
                      <a className="portal-link-pill" href="reseller.php" target="_blank" rel="noopener" title="Buka Portal POS Mitra Reseller &amp; Biller">Mitra POS <span aria-hidden="true">↗</span></a>
                      <a className="portal-link-pill portal-link-wide" id="saasPortalShortcut" href="saas.php" target="_blank" rel="noopener" title="Buka Portal Daftar Sewa Billing SaaS">Sewa Billing (SaaS) <span aria-hidden="true">↗</span></a>
                    </div>
                  </div>
                </nav>

                <div className="sidebar-footer">
                  <div className="sidebar-profile">
                    <div id="userAvatar" className="sidebar-avatar" aria-hidden="true">{initialAvatar}</div>
                    <div className="sidebar-profile-details">
                      <div id="userFullName">{initialName}</div>
                      <div id="userRoleLabel" className="text-muted">{initialRole}</div>
                    </div>
                  </div>
                  <div className="sidebar-footer-actions">
                    <button id="sidebarThemeBtn" type="button" className="btn btn-ghost btn-sm" onClick={() => window.App.toggleSidebarTheme()} title="Ganti mode Gelap / Terang sidebar">☀️ Terang</button>
                    <button type="button" className="btn btn-danger btn-sm" onClick={() => window.App.logout()}>Keluar</button>
                    <button id="pwaInstallBtn" type="button" className="btn btn-ghost btn-sm" style={{ display: 'none' }} onClick={() => window.App.installPwa()}>📱 Install Aplikasi Android</button>
                  </div>
                </div>
              </aside>

              <div className="main-area">
                <header className="topbar">
                  <div className="topbar-left">
                    <button className="btn btn-ghost btn-icon mobile-menu-btn" type="button" aria-label="Buka menu" aria-controls="sidebar" aria-expanded="false" onClick={() => window.App.toggleSidebar()}>☰</button>
                    <div className="topbar-heading">
                      <h1 id="pageTitle" className="page-heading">Executive Command Center</h1>
                      <div id="pageSubtitle" className="page-breadcrumb">Ringkasan Bisnis ISP, Billing &amp; Kesehatan Jaringan Real-Time</div>
                    </div>
                  </div>
                  <div className="topbar-right">
                    <select id="globalPopSelect" className="input" aria-label="Pilih cabang" onChange={event => window.App.setGlobalPop(event.currentTarget.value)}>
                      <option value="">🌐 Semua POP (Nasional)</option>
                    </select>
                    <button id="tenantSubBadge" type="button" className="badge badge-info" style={{ display: 'none', cursor: 'pointer' }} onClick={() => window.App.navigate('saas_manager')} title="Lihat paket sewa"></button>
                    <span id="dbDriverBadge" className="badge badge-muted mono" title="Database yang sedang dipakai">{initialDbDriver}</span>
                    <button className="btn btn-primary btn-sm" onClick={() => window.Views.openCustomerModal()}>+ Pelanggan</button>
                  </div>
                </header>

                <div id="tenantBillingAlertStrip" className="tenant-billing-strip" style={{ display: 'none' }} role="region" aria-label="Peringatan Pembayaran Langganan" />

                <main id="dashboardMain" className="content-wrap" aria-label="Isi dashboard" aria-busy="false" />

                {/* ANDROID / MOBILE BOTTOM NAVIGATION */}
                <nav id="mobileBottomNav" className="mobile-bottom-nav" aria-label="Navigasi Mobile">
                  <button type="button" className="mbn-item" data-route="dashboard" onClick={() => window.App.navigate('dashboard')}>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/></svg>
                    <span>Beranda</span>
                  </button>
                  <button type="button" className="mbn-item" data-route="customers" onClick={() => window.App.navigate('customers')}>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <span>Pelanggan</span>
                  </button>
                  <button type="button" className="mbn-item" data-route="customer_billing" onClick={() => window.App.navigate('customer_billing')}>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
                    <span>Setoran</span>
                  </button>
                  <button type="button" className="mbn-item" data-route="bookings_all" onClick={() => window.App.navigate('bookings')}>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    <span>PSB</span>
                  </button>
                  <button type="button" className="mbn-item" aria-controls="sidebar" aria-expanded="false" onClick={() => window.App.toggleSidebar()}>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                    <span>Menu</span>
                  </button>
                </nav>
              </div>
            </div>

            {/* MODAL & DRAWER ROOTS */}
            <div id="modalRoot"></div>
            <div id="drawerRoot"></div>
            <div id="toastStack" className="toast-stack"></div>
        </>
    );
}
