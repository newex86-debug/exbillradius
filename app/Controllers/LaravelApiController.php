<?php

namespace App\Controllers;

use App\Core\Container;
use App\Core\Response;
use App\Core\Router;
use Illuminate\Http\Request;

final class LaravelApiController
{
    public function __invoke(Request $request): never
    {
        try {
            $router = new Router();
            foreach (['public', 'crm', 'billing', 'network', 'operations', 'booking', 'saas'] as $group) {
                $register = require app_path("Routes/{$group}.php");
                $register($router);
            }

            $action = $request->query()['action'] ?? '';
            $router->dispatch(is_string($action) ? trim($action) : '', Container::bootDefault());
        } catch (\Throwable $error) {
            report($error);
            Response::error('Terjadi kesalahan pada server.', 500);
        }
    }
}
