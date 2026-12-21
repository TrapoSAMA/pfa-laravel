<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateAdminApi;
use App\Models\ApiAdmin;
use App\Support\Pfa\AdminApiAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(AuthenticateAdminApi::class)->group(function (): void {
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
});
