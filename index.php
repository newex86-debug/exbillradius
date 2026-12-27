<?php
/**
 * VizBill — Enterprise Smart ISP Billing & Network Intelligence Suite
 */
require_once __DIR__ . '/app/Core/Bootstrap.php';
$db = \App\Core\Database::getInstance();
$brand = (new \App\Services\BrandingService($db))->getConfig();
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$favUrl = trim((string) ($brand['effective_favicon'] ?? ''));
$favHref = $favUrl !== '' ? $favUrl . (($brand['app_logo_version'] ?? '') !== '' ? '?t=' . $brand['app_logo_version'] : '') : '';
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#0b0f17">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="EXRadius">
  <link rel="manifest" href="manifest.json">
  <link rel="apple-touch-icon" href="assets/icons/icon-192.png">
  <title><?= $h($brand['isp_name'] ?? 'VizBill') ?> — <?= $h($brand['isp_tagline'] ?? 'Smart Enterprise Multi-POP RADIUS Billing & NOC') ?></title>
  <?php if ($favHref !== ''): ?>
    <link id="appFavicon" rel="icon" href="<?= $h($favHref) ?>">
  <?php else: ?>
    <link id="appFavicon" rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'><rect width='64' height='64' rx='16' fill='%230ea5a4'/><text x='50%25' y='54%25' dominant-baseline='middle' text-anchor='middle' font-family='Arial' font-size='34' font-weight='800' fill='%23ffffff'>V</text></svg>">
  <?php endif; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
  <noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet"></noscript>
  <link rel="stylesheet" href="assets/css/nexabill.css?v=10.88">
</head>
<body>

  <!-- AUTH OVERLAY -->
  <div id="authOverlay" class="auth-overlay" style="display:none;">
    <div class="auth-card">
      <div id="authBrandMark" class="brand-mark" style="margin-bottom:22px;">
        <?= \App\Services\BrandingService::renderAppBrandHtml($brand, 'auth') ?>
      </div>
      <h2 style="margin:0 0 6px;font-size:20px;font-weight:700;">Masuk ke Command Center</h2>
      <p class="text-secondary" style="margin:0 0 20px;font-size:13px;">Kelola pelanggan FTTH, auto-isolir MikroTik, tagihan QRIS/VA, dan analitik AI secara real-time.</p>

      <form id="loginForm">
        <div class="form-group">
          <label class="form-label">Username atau Email</label>
          <input class="input" type="text" name="username" value="admin" placeholder="admin" required autocomplete="username">
        </div>
        <div class="form-group">
          <label class="form-label">Password</label>
          <input class="input" type="password" name="password" value="admin123" placeholder="••••••••" required autocomplete="current-password">
        </div>
        <div id="loginError" style="color:var(--rose);font-size:12.5px;margin-bottom:12px;display:none;"></div>
        <button class="btn btn-primary" type="submit" style="width:100%;padding:12px;font-size:14px;">
          Masuk ke Sistem
        </button>
      </form>

      <div class="demo-creds">
        <div style="font-weight:700;color:var(--accent);margin-bottom:5px;">Akun Demo Cepat:</div>
        <div>• Pusat (Semua POP): <code class="mono">admin</code> / <code class="mono">admin123</code></div>
        <div>• Admin Cabang Bandung: <code class="mono">cabang_bdg</code> / <code class="mono">cabang123</code></div>
        <div>• NOC: <code class="mono">noc</code> / <code class="mono">noc123</code> &nbsp;|&nbsp; Finance: <code class="mono">finance</code> / <code class="mono">finance123</code></div>
        <div style="margin-top:8px;padding-top:8px;border-top:1px solid rgba(148,163,184,0.18);">
          Ingin mencoba tampilan pelanggan? <a href="portal.php" style="color:var(--gold);font-weight:700;text-decoration:none;">Buka Portal Pelanggan →</a>
        </div>
      </div>
    </div>
  </div>

  <!-- MAIN APP SHELL -->
  <div id="appShell" class="app-shell" style="display:none;">
    <div id="sidebarBackdrop" class="sidebar-backdrop" onclick="App.toggleSidebar()"></div>
    <aside id="sidebar" class="sidebar sidebar-dark">
      <div class="sidebar-header">
        <div id="sidebarBrandMark" class="brand-mark" style="min-width:0;overflow:hidden;">
          <?= \App\Services\BrandingService::renderAppBrandHtml($brand, 'sidebar') ?>
        </div>
        <button class="btn btn-ghost btn-icon mobile-menu-btn" onclick="App.toggleSidebar()">✕</button>
      </div>

      <div class="sidebar-cta-wrap">
        <button type="button" class="sidebar-cta-btn" onclick="Views.openCustomerModal()">
          <span style="font-size:15px;line-height:1;">⊕</span>
          <span>+ Tambah Pelanggan</span>
        </button>
      </div>

      <div class="sidebar-search-wrap">
        <div class="sidebar-search-box">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input id="sidebarSearchInput" type="search" placeholder="Cari menu..." autocomplete="off" oninput="App.filterSidebarMenu(this.value)">
        </div>
        <button id="sidebarExpandToggleBtn" type="button" class="sidebar-collapse-all-btn" onclick="App.toggleAllNavGroups()" title="Buka / Tutup semua grup menu">⇅</button>
      </div>

      <nav class="sidebar-nav" id="sidebarNav">
        <!-- Pinned Primary Dashboard -->
        <button class="nav-item active" data-route="dashboard" data-search="command center dashboard beranda utama">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/></svg>
          <span class="nav-text">Command Center</span>
        </button>

        <!-- Group 1: Pelanggan & Layanan -->
        <div class="nav-group" data-group="crm">
          <button type="button" class="nav-group-toggle" onclick="App.toggleNavGroup('crm')">
            <span class="nav-group-title"><span class="nav-group-dot"></span>Pelanggan &amp; Layanan</span>
            <svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="nav-group-items">
            <button class="nav-item" data-route="customers" data-search="pelanggan crm pppoe hotspot static dedicated pelanggan gratis free kompensasi barter lahan odp karyawan csr vip tanpa invoice">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
              <span class="nav-text">Pelanggan &amp; CRM</span>
              <span id="badgeCustTotal" class="nav-pill">0</span>
            </button>
            <button class="nav-item" data-route="customer_monitor" data-search="pelanggan online offline pppoe hotspot member sesi radius kick isolir cuti mac coa">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
              <span class="nav-text">Pelanggan Online / Offline</span>
              <span id="badgeCustomerOnline" class="nav-pill" style="display:none;">0</span>
            </button>
            <div class="nav-submenu" id="bookingSubmenuWrap">
              <button type="button" class="nav-item nav-submenu-trigger" id="bookingSubmenuToggle" onclick="App.toggleBookingSubmenu()" data-search="booking instalasi aktivasi psb pasang baru survey teknisi odp spk bast">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                <span class="nav-text">Booking &amp; Instalasi PSB</span>
                <span id="badgeBookings" class="nav-pill gold" style="display:none;">0</span>
                <svg class="nav-sub-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="6 9 12 15 18 9"/></svg>
              </button>
              <div class="nav-submenu-items" id="bookingSubmenuItems">
                <button class="nav-item nav-subitem" data-route="bookings_all" data-stage="all" data-search="semua booking instalasi psb kanban pipeline">
                  <span class="sub-dot" style="background:#38bdf8;"></span>
                  <span class="nav-text">Semua Antrean</span>
                  <span id="badgeBkAll" class="nav-pill">0</span>
                </button>
                <button class="nav-item nav-subitem" data-route="bookings_booked" data-stage="booked" data-search="1 booking masuk baru psb">
                  <span class="sub-dot" style="background:var(--amber);"></span>
                  <span class="nav-text">1. Booking</span>
                  <span id="badgeBkBooked" class="nav-pill" style="display:none;">0</span>
                </button>
                <button class="nav-item nav-subitem" data-route="bookings_scheduled" data-stage="survey_scheduled" data-search="2 terjadwal survey teknisi odp">
                  <span class="sub-dot" style="background:#06b6d4;"></span>
                  <span class="nav-text">2. Terjadwal</span>
                  <span id="badgeBkScheduled" class="nav-pill" style="display:none;">0</span>
                </button>
                <button class="nav-item nav-subitem" data-route="bookings_installing" data-stage="installing" data-search="3 proses instalasi pasang kabel ont">
                  <span class="sub-dot" style="background:var(--purple);"></span>
                  <span class="nav-text">3. Instalasi</span>
                  <span id="badgeBkInstalling" class="nav-pill" style="display:none;">0</span>
                </button>
                <button class="nav-item nav-subitem" data-route="bookings_ready" data-stage="ready_group" data-search="4 siap aktivasi aktif online selesai provisioning radius bast">
                  <span class="sub-dot" style="background:var(--gold);"></span>
                  <span class="nav-text">4. Aktivasi &amp; Aktif</span>
                  <span id="badgeBkReady" class="nav-pill gold" style="display:none;">0</span>
                </button>
                <button class="nav-item nav-subitem" data-route="bookings_cancelled" data-stage="cancelled" data-search="dibatalkan cancel batal">
                  <span class="sub-dot" style="background:var(--rose);"></span>
                  <span class="nav-text">Dibatalkan</span>
                  <span id="badgeBkCancelled" class="nav-pill danger" style="display:none;">0</span>
                </button>
              </div>
            </div>
            <button class="nav-item" data-route="tickets" data-search="tiket gangguan sla teknisi helpdesk">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
              <span class="nav-text">Tiket Gangguan SLA</span>
              <span id="badgeTickets" class="nav-pill" style="display:none;">0</span>
            </button>
            <button class="nav-item" data-route="radar_tikor" data-search="radar tikor gps peta koordinat odp pelanggan belum bayar menunggak terdekat radius maps lokasi">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/><line x1="12" y1="2" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22"/><line x1="2" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22" y2="12"/></svg>
              <span class="nav-text">Radar Tikor GPS</span>
              <span class="nav-pill">RADAR</span>
            </button>
          </div>
        </div>

        <!-- Group 2: Billing & Keuangan -->
        <div class="nav-group" data-group="billing">
          <button type="button" class="nav-group-toggle" onclick="App.toggleNavGroup('billing')">
            <span class="nav-group-title"><span class="nav-group-dot"></span>Billing &amp; Keuangan</span>
            <svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="nav-group-items">
            <button class="nav-item" data-route="customer_billing" data-search="penagihan pelanggan tagih lapangan terima uang janji bayar nota pdf">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
              <span class="nav-text">Penagihan Pelanggan</span>
              <span id="badgeCustomerBilling" class="nav-pill gold" style="display:none;">0</span>
            </button>
            <button class="nav-item" data-route="customer_settlements" data-search="pelunasan pelanggan validasi setoran bukti transfer client area kas">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
              <span class="nav-text">Pelunasan Pelanggan</span>
              <span id="badgeCustomerSettlements" class="nav-pill gold" style="display:none;">0</span>
            </button>
            <button class="nav-item" data-route="invoices" data-search="tagihan invoice auto isolir menunggak janji bayar">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
              <span class="nav-text">Tagihan &amp; Auto-Isolir</span>
              <span id="badgeOverdue" class="nav-pill danger" style="display:none;">0</span>
            </button>
            <button class="nav-item" data-route="finance" data-search="keuangan laporan buku kas global bank saldo berjalan mutasi debet kredit transfer internal laba rugi pengeluaran">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
              <span class="nav-text">Keuangan &amp; Buku Kas</span>
              <span class="nav-pill">KAS &amp; P&amp;L</span>
            </button>
            <button class="nav-item" data-route="tax_report" data-search="laporan pajak ppn keluaran masukan kurang bayar bhp telekomunikasi uso kpu komdigi bakti pnbp simfoni ntpn djp">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 14l4-4 4 4 6-6"/><path d="M17 8h4v4"/></svg>
              <span class="nav-text">Laporan PPN, BHP &amp; USO</span>
              <span class="nav-pill">PAJAK</span>
            </button>
            <button class="nav-item" data-route="incentives_deductions" data-search="insentif potongan manual auto payroll gaji bonus komisi kolektor kasbon cicilan lembur psb sla">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
              <span class="nav-text">Insentif &amp; Potongan</span>
              <span class="nav-pill">AUTO/MAN</span>
            </button>
          </div>
        </div>

        <!-- Group 3: Hotspot & Reseller -->
        <div class="nav-group" data-group="reseller">
          <button type="button" class="nav-group-toggle" onclick="App.toggleNavGroup('reseller')">
            <span class="nav-group-title"><span class="nav-group-dot"></span>Hotspot &amp; Reseller</span>
            <svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="nav-group-items">
            <button class="nav-item" data-route="vouchers" data-search="hotspot voucher wifi batch cetak kartu">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg>
              <span class="nav-text">Hotspot &amp; Voucher</span>
            </button>
            <button class="nav-item" data-route="voucher_monitor" data-search="voucher online offline radius sesi aktif kick blokir mac coa">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="2"/><path d="M16.24 7.76a6 6 0 0 1 0 8.49m-8.48-.01a6 6 0 0 1 0-8.49m11.31-2.82a10 10 0 0 1 0 14.14m-14.14 0a10 10 0 0 1 0-14.14"/></svg>
              <span class="nav-text">Voucher Online / Offline</span>
              <span id="badgeVoucherOnline" class="nav-pill" style="display:none;">0</span>
            </button>
            <button class="nav-item" data-route="voucher_sales" data-search="penjualan voucher penjualan reseller kantor system kasir pos transfer qris portal">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
              <span class="nav-text">Penjualan Voucher</span>
              <span id="badgeVoucherSalesToday" class="nav-pill gold">POS</span>
            </button>
            <button class="nav-item" data-route="resellers" data-search="reseller loket biller mitra agen ppob deposit">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l2-4h14l2 4"/><path d="M3 9h18v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9z"/><path d="M9 22V12h6v10"/></svg>
              <span class="nav-text">Reseller &amp; Loket Biller</span>
              <span id="badgePendingTopup" class="nav-pill gold">MITRA</span>
            </button>
            <button class="nav-item" data-route="reseller_billing" data-search="penagihan reseller voucher kasbon konsinyasi terima uang janji bayar">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><path d="M7 15h3"/></svg>
              <span class="nav-text">Penagihan Reseller</span>
              <span id="badgeResellerBilling" class="nav-pill danger" style="display:none;">0</span>
            </button>
            <button class="nav-item" data-route="reseller_settlements" data-search="pelunasan reseller validasi setoran kasbon konsinyasi buku kas">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
              <span class="nav-text">Pelunasan Reseller</span>
              <span id="badgeResellerSettlements" class="nav-pill gold" style="display:none;">0</span>
            </button>
            <button class="nav-item" data-route="voucher_finance" data-search="keuangan voucher profitabilitas komisi kasbon konsinyasi arus kas hotspot">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
              <span class="nav-text">Keuangan Voucher</span>
              <span class="nav-pill">P&amp;L</span>
            </button>
          </div>
        </div>

        <!-- Unified Tabbed Hubs -->
        <button class="nav-item" data-route="network_hub" data-search="jaringan noc radius nas server aaa coa pod freeradius data router mikrotik winbox backup failover live router traffic sesi pppoe data jaringan odp peta ftth olt socket port fisik vlan redaman optik radar tikor gps pelanggan belum bayar terdekat remote ont ip proxy modem webui tunnel nat">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="8" rx="2"/><rect x="2" y="13" width="20" height="8" rx="2"/><line x1="6" y1="7" x2="6.01" y2="7"/><line x1="6" y1="17" x2="6.01" y2="17"/></svg>
          <span class="nav-text">Jaringan &amp; NOC</span>
          <span class="nav-pill">6 TAB</span>
        </button>

        <button class="nav-item" data-route="master_hub" data-search="master data wilayah area desa ont cpe paket internet bandwidth speed profil pop cabang karyawan payroll gaji hr bpjs pph jabatan pengaturan invoice siklus prorata jatuh tempo payment gateway qris virtual account tripay midtrans xendit">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h7"/><circle cx="17" cy="18" r="3"/></svg>
          <span class="nav-text">Master Data</span>
          <span class="nav-pill">6 TAB</span>
        </button>

        <button class="nav-item" data-route="system_hub" data-search="komunikasi sistem smart ai insights churn proyeksi anomali whatsapp wa gateway broadcast template pengaturan audit logo branding tema user saas sewa tenant penyewa langganan siklus penagihan payment gateway tripay midtrans xendit duitku transfer manual kalkulator modal margin bep migrasi import csv rsc sql rlradius mixradius mikhmon freeradius sebelah">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
          <span class="nav-text">Komunikasi &amp; Sistem</span>
          <span class="nav-pill">5 TAB</span>
        </button>

        <!-- Compact Portal Shortcuts -->
        <div class="portal-links-wrap" id="sidebarPortalsWrap">
          <div class="portal-links-title">Portal Mandiri</div>
          <div class="portal-links-grid">
            <a class="portal-link-pill" href="portal.php" target="_blank" title="Buka Portal Pelanggan">👤 Pelanggan ↗</a>
            <a class="portal-link-pill accent" href="reseller.php" target="_blank" title="Buka Portal POS Mitra Reseller &amp; Biller">🏪 Mitra POS ↗</a>
            <a class="portal-link-pill" href="saas.php" target="_blank" title="Buka Portal Daftar Sewa Billing SaaS" style="grid-column:1/-1;">💼 Portal Sewa Billing (SaaS) ↗</a>
          </div>
        </div>
      </nav>

      <div class="sidebar-footer">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
          <div id="userAvatar" style="width:36px;height:36px;border-radius:10px;background:#1e293b;border:1px solid rgba(148,163,184,0.28);color:#f8fafc;font-weight:800;display:flex;align-items:center;justify-content:center;">R</div>
          <div style="min-width:0;flex:1;">
            <div id="userFullName" style="font-weight:700;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Admin</div>
            <div id="userRoleLabel" class="text-muted" style="font-size:11px;text-transform:uppercase;">SUPERADMIN</div>
          </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button id="sidebarThemeBtn" type="button" class="btn btn-ghost btn-sm" onclick="App.toggleSidebarTheme()" title="Ganti mode Gelap / Terang sidebar" style="padding:5px 10px;">☀️ Terang</button>
          <button class="btn btn-danger btn-sm" style="flex:1;" onclick="App.logout()">Keluar</button>
          <button id="pwaInstallBtn" type="button" class="btn btn-ghost btn-sm" style="display:none;width:100%;margin-top:2px;" onclick="App.installPwa()">📱 Install Aplikasi Android</button>
        </div>
      </div>
    </aside>

    <div class="main-area">
      <header class="topbar">
        <div class="topbar-left">
          <button class="btn btn-ghost btn-icon mobile-menu-btn" onclick="App.toggleSidebar()">☰</button>
          <div>
            <h1 id="pageTitle" class="page-heading">Executive Command Center</h1>
            <div id="pageSubtitle" class="page-breadcrumb">Ringkasan Bisnis ISP, Billing &amp; Kesehatan Jaringan Real-Time</div>
          </div>
        </div>
        <div class="topbar-right">
          <select id="globalPopSelect" class="input" style="width:236px;padding:7px 28px 7px 11px;font-size:12.5px;font-weight:600;" onchange="App.setGlobalPop(this.value)">
            <option value="">🌐 Semua POP (Nasional)</option>
          </select>
          <span id="tenantSubBadge" class="badge badge-info" style="display:none;cursor:pointer;" onclick="App.navigate('saas_manager')" title="Klik untuk melihat kuota paket sewa &amp; kembali ke Panel Owner"></span>
          <span id="dbDriverBadge" class="badge badge-muted mono">DB</span>
          <button class="btn btn-primary btn-sm" onclick="Views.openCustomerModal()">+ Pelanggan</button>
        </div>
      </header>

      <main id="viewContainer" class="content-wrap">
        <div class="card" style="text-align:center;padding:50px;">Memuat VizBill...</div>
      </main>

      <!-- ANDROID / MOBILE BOTTOM NAVIGATION -->
      <nav id="mobileBottomNav" class="mobile-bottom-nav" aria-label="Navigasi Mobile">
        <button type="button" class="mbn-item active" data-route="dashboard" onclick="App.navigate('dashboard')">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/></svg>
          <span>Beranda</span>
        </button>
        <button type="button" class="mbn-item" data-route="customers" onclick="App.navigate('customers')">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
          <span>Pelanggan</span>
        </button>
        <button type="button" class="mbn-item" data-route="customer_billing" onclick="App.navigate('customer_billing')">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
          <span>Tagih</span>
        </button>
        <button type="button" class="mbn-item" data-route="bookings_all" onclick="App.navigate('bookings')">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
          <span>PSB</span>
        </button>
        <button type="button" class="mbn-item" onclick="App.toggleSidebar()">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
          <span>Menu</span>
        </button>
      </nav>
    </div>
  </div>

  <!-- MODAL & DRAWER ROOTS -->
  <div id="modalRoot"></div>
  <div id="drawerRoot"></div>
  <div id="toastStack" class="toast-stack"></div>

  <script src="assets/js/charts.js?v=10.88"></script>
  <script src="assets/js/app.js?v=10.88"></script>
  <script type="module" src="assets/js/views.js?v=10.88"></script>
</body>
</html>
