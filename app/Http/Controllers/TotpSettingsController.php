<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Config;
use App\Support\Pfa\Languages;
use App\Support\Pfa\Login;
use App\Support\Pfa\TotpPf;
use App\Support\PostfixAdmin;
use Exception;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;

final class TotpSettingsController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        $portal = $request->is('users/*') ? 'mailbox' : 'admin';
        $session = $request->session();
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }
        $username = $session->get("pfa.$portal.username");
        if (! is_string($username)) {
            return redirect()->route("postfixadmin.$portal.login");
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        if (! Config::bool('totp')) {
            return redirect()->route("postfixadmin.$portal.main");
        }

        $table = table_by_key($portal);
        $account = db_query_one("SELECT username FROM $table WHERE username = :username AND active = :active", [
            'username' => $username,
            'active' => true,
        ]);
        if (! is_string($account['username'] ?? null)) {
            abort(403);
        }
        $username = $account['username'];

        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels(is_string($language) ? $language : 'en');
        $login = new Login($portal);
        $totp = new TotpPf($portal, $login);
        $errors = [];
        $route = "postfixadmin.$portal.totp";

        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            abort_unless(in_array($action, ['enable', 'disable'], true), 400);
            $key = 'pfa-totp-settings:'.hash('sha256', $portal.'|'.$username.'|'.$request->ip());
            abort_if(RateLimiter::tooManyAttempts($key, 8), 429);
            RateLimiter::increment($key, 60);
            $currentCode = $request->input('fTOTP_current', '');
            if (! is_string($currentCode)) {
                abort(400);
            }
            $password = $request->input('fPassword_current');
            $code = $request->input('fTOTP_code');
            if (! is_string($password) || ! $login->login($username, $password)) {
                $errors[] = $labels['pPassword_password_current_text_error'];
            } else {
                $secret = null;
                if ($action === 'enable') {
                    $secret = $this->challengeSecret($request->input('enrollment'), $portal, $username, $session->getId());
                    if ($secret === null || ! is_string($code) || ! $totp->checkTOTP($secret, $code)) {
                        $errors[] = $labels['pTOTP_code_mismatch'];
                    }
                }

                if ($errors === []) {
                    try {
                        $roles = $portal === 'admin' ? ['admin'] : ['user'];
                        if ($backend->asActor($username, $roles, fn (): bool => $totp->changeTOTP_secret($username, $secret, $password, $currentCode))) {
                            RateLimiter::clear($key);
                            $session->forget(["pfa.$portal", "pfa.{$portal}_pending"]);
                            $session->regenerate(true);

                            return redirect()->route("postfixadmin.$portal.login")->with('pfa.admin_messages', [$labels['pTotp_stored']]);
                        }
                        $errors[] = $labels['pTOTP_code_mismatch'];
                    } catch (Exception $error) {
                        if ($error->getMessage() === $labels['mailbox_post_TOTP_change_failed']) {
                            $errors[] = $labels['mailbox_post_TOTP_change_failed'];
                        } else {
                            report($error);
                        }
                    }
                    if ($errors === []) {
                        $errors[] = Config::lang_f('pTOTP_secret_result_error', $username);
                    }
                }
            }
        }

        [$secret, $qr] = $totp->generate($username);
        $challenge = Crypt::encrypt([
            'expires' => time() + 600, 'portal' => $portal, 'username' => $username,
            'session' => $session->getId(), 'secret' => $secret,
        ]);
        $enabled = $totp->usesTOTP($username);
        $backUrl = route("postfixadmin.$portal.main");
        $actionUrl = route($route);

        return view('postfixadmin.totp-settings', compact(
            'actionUrl', 'backUrl', 'challenge', 'enabled', 'errors', 'labels', 'language', 'qr', 'secret', 'username',
        ));
    }

    private function challengeSecret(mixed $encrypted, string $portal, string $username, string $sessionId): ?string
    {
        if (! is_string($encrypted)) {
            return null;
        }
        try {
            $data = Crypt::decrypt($encrypted);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($data) || ($data['expires'] ?? 0) < time() || ($data['portal'] ?? null) !== $portal
            || ($data['username'] ?? null) !== $username || ($data['session'] ?? null) !== $sessionId) {
            return null;
        }

        return is_string($data['secret'] ?? null) ? $data['secret'] : null;
    }
}
