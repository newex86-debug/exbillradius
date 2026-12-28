<?php

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\ServiceProvider as InertiaServiceProvider;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Core/Bootstrap.php';

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([InertiaServiceProvider::class])
    ->withRouting(using: static function (): void {
        Route::group([], base_path('routes/http.php'));
    })
    ->withExceptions()
    ->create();
