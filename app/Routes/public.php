<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Response;
use App\Core\Router;

return static function (Router $router): void {
    // Infrastructure & VPS health probe (read-only)
    $router->publicRoute('health', function (Container $c): void {
        $db = $c->get('db');
        $mig = $db->queryOne('SELECT COUNT(*) AS cnt FROM schema_migrations');
        $qStats = $c->get('queue')->stats();
        Response::ok([
            'status'      => 'healthy',
            'php_version' => PHP_VERSION,
            'db_driver'   => strtoupper($db->driver()),
            'migrations'  => (int) ($mig['cnt'] ?? 0),
            'queue'       => $qStats,
            'timestamp'   => date('c'),
        ]);
    });

    // Staff Auth
    $router->publicRoute('auth_login', function (Container $c): void {
        $in = Response::input();
        $username = trim((string) ($in['username'] ?? ''));
        $rateKey = \App\Core\RateLimiter::clientIp() . '|' . strtolower($username);
        $retry = \App\Core\RateLimiter::retryAfter('staff_login', $rateKey, 10, 300);
        if ($retry > 0) {
            Response::error("Terlalu banyak percobaan login gagal. Coba lagi dalam {$retry} detik.", 429);
        }
        $u = $c->get('auth')->login($username, (string) ($in['password'] ?? ''));
        if (!$u) {
            \App\Core\RateLimiter::hit('staff_login', $rateKey, 300);
            Response::error('Username atau password salah.', 401);
        }
        \App\Core\RateLimiter::clear('staff_login', $rateKey);
        Response::ok($u, 'Login berhasil.');
    });

    $router->publicRoute('auth_me', function (Container $c): void {
        $u = $c->get('auth')->user();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $branding = $c->get('brandingSvc')->getConfig();
        $ctx = \App\Core\TenantContext::current();
        $tSub = !empty($ctx['is_landlord']) ? null : $c->get('saasSvc')->getTenantSubscriptionStatus($c->get('db'));
        Response::ok([
            'authenticated' => $u !== null,
            'user'          => $u,
            'isp_name'      => $branding['isp_name'] ?? 'VizBill',
            'isp_tagline'   => $branding['isp_tagline'] ?? 'Smart ISP Billing Suite',
            'branding'      => $branding,
            'db_driver'     => strtoupper($c->get('db')->driver()),
            'tenant_slug'   => $ctx['slug'] ?? 'default',
            'is_landlord'   => !empty($ctx['is_landlord']),
            'tenant_preview' => \App\Core\TenantContext::isPreviewMode(),
            'tenant_suspended' => !empty($ctx['suspended']),
            'tenant_suspend_reason' => (string) ($ctx['suspend_reason'] ?? ''),
            'subscription'  => $tSub,
        ]);
    });

    $router->publicRoute('auth_logout', function (Container $c): void {
        $c->get('auth')->logout();
        $clearedPreview = \App\Core\TenantContext::clearPreviewCookie();
        Response::ok(['cleared_preview' => $clearedPreview], 'Logout berhasil.');
    });

    // Customer Portal
    $router->publicRoute('portal_login', fn (Container $c) => $c->get('opsCtrl')->portalLogin());
    $router->publicRoute('portal_logout', function (): void {
        unset($_SESSION['portal_customer_id']);
        Response::ok(null, 'Berhasil keluar dari portal.');
    });
    $router->publicRoute('portal_dashboard', fn (Container $c) => $c->get('opsCtrl')->portalDashboard());
    $router->publicRoute('portal_pay', fn (Container $c) => $c->get('opsCtrl')->portalPay());
    $router->publicRoute('portal_upload_proof', fn (Container $c) => $c->get('opsCtrl')->portalUploadProof());
    $router->publicRoute('portal_ticket', fn (Container $c) => $c->get('opsCtrl')->portalCreateTicket());

    // Public Payment Gateway Checkout
    $router->publicRoute('pg_public_channels', fn (Container $c) => $c->get('pgCtrl')->publicChannels());
    $router->publicRoute('pg_public_create', fn (Container $c) => $c->get('pgCtrl')->publicCreate());
    $router->publicRoute('pg_public_status', fn (Container $c) => $c->get('pgCtrl')->publicStatus());
    $router->publicRoute('pg_public_simulate', fn (Container $c) => $c->get('pgCtrl')->publicSimulatePay());

    // Public Hotspot Portal Self-Purchase (/hotspot/beli)
    $router->publicRoute('hotspot_portal_catalog', fn (Container $c) => $c->get('opsCtrl')->hotspotPortalCatalog());
    $router->publicRoute('hotspot_portal_buy', fn (Container $c) => $c->get('opsCtrl')->hotspotPortalBuy());

    // Public Self-Service Booking & Live Installation Tracker
    $router->publicRoute('booking_public_catalog', fn (Container $c) => $c->get('bookCtrl')->publicCatalog());
    $router->publicRoute('booking_public_create', fn (Container $c) => $c->get('bookCtrl')->publicCreate());
    $router->publicRoute('booking_public_track', fn (Container $c) => $c->get('bookCtrl')->publicTrack());
};
