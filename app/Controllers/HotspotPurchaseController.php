<?php

namespace App\Controllers;

use App\Core\Database;
use App\Services\BrandingService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class HotspotPurchaseController
{
    public function __invoke(Request $request): Response
    {
        $brand = (new BrandingService(Database::getInstance()))->getConfig();

        return Inertia::render('HotspotPurchase', [
            'ispName' => $brand['isp_name'] ?? 'VizBill',
            'basePath' => $request->getBasePath(),
        ]);
    }
}
