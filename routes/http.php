<?php

use App\Controllers\DashboardPageController;
use App\Controllers\HotspotPurchaseController;
use App\Controllers\LaravelApiController;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;

Route::middleware(Middleware::class)->group(static function (): void {
    Route::get('/', DashboardPageController::class)->name('dashboard');
    Route::get('/index.php', DashboardPageController::class);
    Route::get('/panel', DashboardPageController::class)->name('panel');
    Route::get('/login', DashboardPageController::class)->name('login');
    Route::get('/hotspot/beli', HotspotPurchaseController::class)->name('hotspot.purchase');
    Route::get('/hotspot_beli.php', HotspotPurchaseController::class);
});
Route::any('/api.php', LaravelApiController::class)->name('api');
