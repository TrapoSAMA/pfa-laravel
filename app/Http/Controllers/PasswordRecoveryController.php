<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PasswordRecoveryDelivery;
use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use Throwable;

final class PasswordRecoveryController
{
    public function __invoke(Request $request, PostfixAdmin $backend, PasswordRecoveryDelivery $delivery): RedirectResponse|View
    {
        $portal = PasswordRecoveryPortal::fromRequest($request);
        abort_unless($backend->hasSupportedSchema(), 503);
        abort_unless($portal === 'admin'
            ? (bool) Config::read('forgotten_admin_password_reset')
            : Config::read('forgotten_user_password_reset') && ! Config::read('mailbox_postpassword_script'), 404);

        $language = $request->session()->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        if ($request->isMethod('POST')) {
            $username = $request->input('fUsername');
            abort_unless(is_string($username) && trim($username) !== '', 400);

            $key = "pfa-$portal-password-recovery:".$request->ip();
            abort_if(RateLimiter::tooManyAttempts($key, 5), 429);
            RateLimiter::hit($key, 60);

            $started = microtime(true);
            try {
                $configuredUrl = config('app.url');
                $delivery->send($portal, trim($username), is_string($configuredUrl) ? $configuredUrl : null);
            } catch (Throwable $error) {
                // A provider exception can contain the recovery message or token.
                error_log('PostfixAdmin password recovery failed: '.get_class($error));
            }

            $remaining = (int) ((2.0 - (microtime(true) - $started)) * 1_000_000);
            if ($remaining > 0) {
                usleep($remaining);
            }

            return redirect()->route("postfixadmin.$portal.password_recover")
                ->with('pfa.admin_messages', [$labels['pPassword_recovery_processed']]);
        }

        return view('postfixadmin.password-recovery', compact('labels', 'language', 'portal'));
    }
}
