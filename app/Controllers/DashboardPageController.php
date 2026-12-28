<?php

namespace App\Controllers;

use App\Core\Database;
use App\Services\BrandingService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardPageController
{
    public function __invoke(Request $request): Response
    {
        $database = Database::getInstance();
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
        ]);
    }
}
