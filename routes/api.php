<?php

declare(strict_types=1);

use App\Http\Controllers\ApiResourceController;
use App\Http\Middleware\AuthenticateAdminApi;
use App\Models\ApiAdmin;
use App\Support\Pfa\AdminApiAccess;
use App\Support\Pfa\ApiResources;
use App\Support\Pfa\Config;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(AuthenticateAdminApi::class)->group(function (): void {
    Route::get('/', static fn () => response()->json([
        'name' => 'PostfixAdmin API',
        'version' => 'v1',
        'status' => 'ok',
        'authentication' => 'Bearer',
        'documentation' => Config::bool('api_docs_enabled') ? route('postfixadmin.admin.api_docs') : null,
    ], 200, ['Cache-Control' => 'no-store, private']))->name('api.v1.index');

    Route::get('me', static function (Request $request) {
        /** @var ApiAdmin $admin */
        $admin = $request->user();

        return response()->json(['username' => $admin->getAuthIdentifier()], 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    })->name('api.v1.me');

    Route::get('me/permissions', static function (Request $request) {
        /** @var ApiAdmin $admin */
        $admin = $request->user();
        $access = new AdminApiAccess($admin);

        return response()->json([
            'abilities' => $access->abilities(),
            'domains' => $access->domains('domains:read'),
        ], 200, ['Cache-Control' => 'private, no-store']);
    })->name('api.v1.permissions');

    foreach ([...array_keys(ApiResources::ACCOUNTS), 'domain-aliases', 'vacation', 'logs'] as $resource) {
        $routes = ['index' => [['GET', 'HEAD'], $resource]];
        if ($resource !== 'logs') {
            $routes['show'] = [['GET', 'HEAD'], $resource.'/{id}'];
        }
        if (! in_array($resource, ['quotas', 'logs'], true)) {
            $routes['create'] = [['POST'], $resource];
            $routes['update'] = [['PUT', 'PATCH'], $resource.'/{id}'];
            $routes['delete'] = [['DELETE'], $resource.'/{id}'];
        }
        foreach ($routes as $action => [$methods, $path]) {
            Route::match($methods, $path, ApiResourceController::class)
                ->defaults('resource', $resource)->name("api.v1.$resource.$action");
        }
    }
});
