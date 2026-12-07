<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use App\Support\Pfa\Login;
use Throwable;

final class PasswordRecoveryController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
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
                $this->sendRecovery($portal, trim($username));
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

    private function sendRecovery(string $portal, string $username): void
    {
        $table = table_by_key($portal);
        $account = db_query_one("SELECT email_other, phone FROM $table WHERE username = :username AND active = :active", [
            'username' => $username,
            'active' => true,
        ]);
        if ($account === null) {
            return;
        }
        $email = trim((string) ($account['email_other'] ?? ''));
        $phone = trim((string) ($account['phone'] ?? ''));
        $sms = Config::read('sms_send_function');
        $root = $email === '' ? null : $this->canonicalRoot();
        if ($email !== '' ? $root === null : ($phone === '' || ! is_callable($sms))) {
            return;
        }

        $code = (new Login($portal))->generatePasswordRecoveryCode($username);
        if ($code === false) {
            return;
        }

        if ($email !== '') {
            $path = $portal === 'mailbox' ? '/users/password-change.php' : '/password-change.php';
            $url = $root.$path.'?'.http_build_query(['username' => $username, 'code' => $code], '', '&', PHP_QUERY_RFC3986);
            smtp_mail(to: $email, from: smtp_get_admin_email(false), subject_or_data: Config::lang('pPassword_welcome'), body: Config::lang_f('pPassword_recovery_email_body', $url));
        } else {
            $sms($phone, Config::lang_f('pPassword_recovery_sms_body', $code));
        }
    }

    private function canonicalRoot(): ?string
    {
        $url = config('app.url');
        $parts = is_string($url) ? parse_url($url) : false;
        if (! is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            return null;
        }

        return rtrim($url, '/');
    }
}
