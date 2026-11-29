<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Admin;
use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\Pfa\Languages;
use App\Support\Pfa\Login;
use App\Support\Pfa\MailboxHandler;
use App\Support\Pfa\PasswordChangeAttempt;
use App\Support\Pfa\TotpPf;

final class RecoveredPasswordController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|Response
    {
        $portal = $request->is('users/*') ? 'mailbox' : 'admin';
        abort_unless($backend->hasSupportedSchema(), 503);
        abort_unless($portal === 'admin'
            ? (bool) Config::read('forgotten_admin_password_reset')
            : Config::read('forgotten_user_password_reset') && ! Config::read('mailbox_postpassword_script'), 404);

        $session = $request->session();
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $username = $request->isMethod('POST') ? $request->input('fUsername') : $request->query('username');
        $code = $request->isMethod('POST') ? $request->input('fCode') : $request->query('code');
        $username = is_string($username) ? trim($username) : '';
        $code = is_string($code) ? trim($code) : '';
        $showTotp = Config::bool('totp');
        $errors = [];

        if ($request->isMethod('POST')) {
            $password = $request->input('fPassword');
            $confirmation = $request->input('fPassword2');
            $totpCode = $request->input('fTOTP_code') ?? '';
            $key = "pfa-$portal-password-change:".$request->ip();
            abort_if(RateLimiter::tooManyAttempts($key, 10), 429);

            if (! is_string($password) || $password === '' || $password !== $confirmation) {
                $errors[] = $labels['pPassword_password_text_error'];
            } elseif ($username === '' || $code === '' || ! is_string($totpCode)) {
                $errors[] = $labels['pPassword_code_text_error'];
            } else {
                $result = $portal === 'admin'
                    ? (new Admin)->recover($username, $code, $totpCode, $password, $confirmation)
                    : PasswordChangeAttempt::run(new MailboxHandler, new TotpPf('mailbox', new Login('mailbox')), $username, $code, $totpCode, $password, $confirmation);
                if ($result['success']) {
                    RateLimiter::clear($key);
                    $session->forget(["pfa.$portal", "pfa.{$portal}_pending"]);
                    $session->regenerate(true);

                    return redirect()->route("postfixadmin.$portal.login")
                        ->with('pfa.admin_messages', [Config::lang_f('pPassword_result_success', $username)])
                        ->header('Referrer-Policy', 'no-referrer');
                }
                $errors = $result['errors'];
            }
            RateLimiter::hit($key, 60);
        }

        return response()->view('postfixadmin.password-change', compact(
            'code', 'errors', 'labels', 'language', 'portal', 'showTotp', 'username',
        ), 200, ['Referrer-Policy' => 'no-referrer']);
    }
}
