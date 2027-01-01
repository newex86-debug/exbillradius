<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\TenantContext;
use App\Services\BrandingService;
use App\Services\SaasService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardPageController
{
    public function __invoke(Request $request): Response|\Illuminate\Http\Response
    {
        $database = Database::getInstance();
        $auth = new Auth($database);
        $initialUser = $auth->user();
        $ctx = TenantContext::current();
        $isPanelPath = in_array(ltrim($request->getPathInfo(), '/'), ['panel', 'login', 'admin'], true)
            || $request->boolean('panel')
            || ($request->query('tenant') === 'default');
        if (!empty($ctx['is_landlord']) && $initialUser === null && !$isPanelPath) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            ob_start();
            require app_path('Views/saas_website.php');
            $html = (string) ob_get_clean();
            return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
        }
        $tSub = !empty($ctx['is_landlord']) ? null : (new SaasService())->getTenantSubscriptionStatus($database);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $brand = (new BrandingService($database))->getConfig();
        $favicon = trim((string) ($brand['effective_favicon'] ?? ''));
        $version = $brand['app_logo_version'] ?? '';
        $faviconUrl = $favicon !== '' && $version !== '' ? $favicon . '?t=' . $version : $favicon;

        return Inertia::render('Dashboard', [
            'title' => ($brand['isp_name'] ?? 'VizBill') . ' — ' . ($brand['isp_tagline'] ?? 'Smart Enterprise Multi-POP RADIUS Billing & NOC'),
            'basePath' => $request->getBasePath(),
            'faviconUrl' => $faviconUrl,
            'authBrand' => BrandingService::renderAppBrandHtml($brand, 'auth'),
            'sidebarBrand' => BrandingService::renderAppBrandHtml($brand, 'sidebar'),
            'initialAuth' => [
                'authenticated'         => $initialUser !== null,
                'user'                  => $initialUser,
                'isp_name'              => $brand['isp_name'] ?? 'VizBill',
                'isp_tagline'           => $brand['isp_tagline'] ?? 'Smart ISP Billing Suite',
                'branding'              => $brand,
                'db_driver'             => strtoupper($database->driver()),
                'tenant_slug'           => $ctx['slug'] ?? 'default',
                'is_landlord'           => !empty($ctx['is_landlord']),
                'tenant_preview'        => TenantContext::isPreviewMode(),
                'tenant_suspended'      => !empty($ctx['suspended']),
                'tenant_suspend_reason' => (string) ($ctx['suspend_reason'] ?? ''),
                'subscription'          => $tSub,
            ],
        ]);
    }
}
