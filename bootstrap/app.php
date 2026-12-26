<?php

use App\Support\PostfixAdmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withCommands([\App\Console\ManagePostfixAdmin::class])
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trimStrings(except: ['fPassword', 'fPassword_current', 'fPassword2', 'fAppPass', 'setup_password', 'new_setup_password', 'password2', 'fBody', 'message', fn (Request $request): bool => $request->is('edit.php', 'users/edit.php')]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request): ?Response {
            if ($exception->getStatusCode() !== 419 || $request->expectsJson() || $request->is('api/*')) {
                return null;
            }

            $language = $request->hasSession() ? $request->session()->get('pfa.language', 'en') : 'en';
            $labels = [];
            if (config('postfixadmin.configured')) {
                try {
                    $labels = app(PostfixAdmin::class)->labels($language);
                } catch (\Throwable $error) {
                    report($error);
                    $language = 'en';
                }
            }

            return response()->view('errors.419', [
                'language' => $language,
                'title' => $labels['session_expired_title'] ?? 'Page expired',
                'message' => $labels['session_expired_message'] ?? 'Click Continue, then try your action again.',
                'button' => $labels['session_expired_button'] ?? 'Continue',
                'continueUrl' => $request->is('users/*') ? url('/users') : route('postfixadmin.admin.main'),
            ], 419, [
                'Cache-Control' => 'no-store, private',
                'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'",
                'X-Frame-Options' => 'DENY',
            ]);
        });
        $exceptions->dontFlash(['fPassword', 'fPassword_current', 'fPassword2', 'fTOTP_code', 'fAppPass', 'fCode', 'setup_password', 'new_setup_password', 'password2', 'value', 'enrollment']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
