<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Config;
use App\Support\Pfa\Languages;
use App\Support\Pfa\Login;
use App\Support\Pfa\TotpPf;
use App\Support\PortalSession;
use App\Support\PostfixAdmin;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class LoginController
{
    public function __construct(private readonly PostfixAdmin $backend) {}

    public function show(Request $request): RedirectResponse|View
    {
        $portal = $this->portal($request);
        $this->checkSchema();

        if ($request->session()->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }

        $request->session()->forget("pfa.$portal");
        $language = $request->session()->get('pfa.language');
        $language = is_string($language) ? $language : Languages::check_language(false);

        return view('postfixadmin.login', [
            'portal' => $portal,
            'labels' => $this->backend->labels($language),
            'language' => $language,
            'languages' => Languages::$SUPPORTED_LANGUAGES,
            'recoveryEnabled' => $portal === 'admin'
                ? Config::bool('forgotten_admin_password_reset')
                : Config::bool('forgotten_user_password_reset') && ! Config::read('mailbox_postpassword_script'),
        ]);
    }

    public function authenticate(Request $request): RedirectResponse
    {
        $portal = $this->portal($request);
        $this->checkSchema();

        if ($request->session()->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }

        $request->session()->forget("pfa.$portal");
        $language = $request->input('lang');
        if (is_string($language) && isset(Languages::$SUPPORTED_LANGUAGES[$language])) {
            $request->session()->put('pfa.language', $language);
        }

        $username = $request->input('fUsername');
        $password = $request->input('fPassword');
        $username = is_string($username) ? trim($username) : '';
        $key = "pfa-$portal-login:".$request->ip();

        if (RateLimiter::tooManyAttempts($key, 10)) {
            abort(429);
        }

        $login = new Login($portal);
        $account = $username !== '' && is_string($password) ? $login->verifiedAccount($username, $password) : null;
        if ($account === null) {
            RateLimiter::increment($key, 60);
            error_log(sprintf(
                'PostfixAdmin %s login failed (username: %s, ip_address: %s)',
                $portal === 'admin' ? 'admin' : 'user',
                preg_replace('/[\x00-\x1f\x7f]/', '', $username),
                $request->ip(),
            ));

            return redirect()->route("postfixadmin.$portal.login")->with("pfa.{$portal}_login_failed", true);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate(true);

        $state = PortalSession::fromAccount($portal, $account);
        if ((new TotpPf($portal, $login))->usesTOTP($state['username'])) {
            $request->session()->put("pfa.{$portal}_pending", $state);

            return redirect()->route("postfixadmin.$portal.mfa");
        }

        return $this->complete($request, $state);
    }

    public function mfa(Request $request): RedirectResponse|View
    {
        $portal = $this->portal($request);
        $this->checkSchema();
        $state = $request->session()->get("pfa.{$portal}_pending");
        $username = is_array($state) ? ($state['username'] ?? null) : null;

        if (! is_string($username) || ! Config::bool('totp')) {
            $request->session()->forget("pfa.{$portal}_pending");

            return redirect()->route(
                $request->session()->has("pfa.$portal") ? "postfixadmin.$portal.main" : "postfixadmin.$portal.login",
            );
        }

        $language = $request->session()->get('pfa.language');
        $language = is_string($language) ? $language : Languages::check_language(false);

        return view('postfixadmin.mfa', [
            'portal' => $portal,
            'labels' => $this->backend->labels($language),
            'language' => $language,
        ]);
    }

    public function confirmMfa(Request $request): RedirectResponse
    {
        $portal = $this->portal($request);
        $this->checkSchema();
        $state = $request->session()->get("pfa.{$portal}_pending");
        $username = is_array($state) ? ($state['username'] ?? null) : null;

        if (! is_string($username) || ! Config::bool('totp')) {
            $request->session()->forget("pfa.{$portal}_pending");

            return redirect()->route("postfixadmin.$portal.login");
        }

        $key = "pfa-$portal-mfa:".hash('sha256', strtolower($username).'|'.$request->ip());
        abort_if(RateLimiter::tooManyAttempts($key, 8), 429);

        $code = $request->input('fTOTP_code');
        $totp = new TotpPf($portal, new Login($portal));
        if (! is_string($code) || ! preg_match('/\A[0-9]{6}\z/', $code) || ! $totp->checkUserTOTP($username, $code)) {
            RateLimiter::increment($key, 60);
            error_log(sprintf(
                'PostfixAdmin %s second factor login failed (username: %s, ip_address: %s)',
                $portal === 'admin' ? 'admin' : 'user',
                preg_replace('/[\x00-\x1f\x7f]/', '', $username),
                $request->ip(),
            ));

            return redirect()->route("postfixadmin.$portal.mfa")->with("pfa.{$portal}_mfa_failed", true);
        }

        RateLimiter::clear($key);

        return $this->complete($request, $state);
    }

    public function endSession(Request $request): RedirectResponse
    {
        $portal = $this->portal($request);
        $request->session()->forget(["pfa.$portal", "pfa.{$portal}_pending"]);
        $request->session()->regenerate(true);

        return redirect()->route("postfixadmin.$portal.login");
    }

    private function portal(Request $request): string
    {
        return $request->is('users/*') ? 'mailbox' : 'admin';
    }

    private function checkSchema(): void
    {
        abort_unless($this->backend->hasSupportedSchema(), 503);
    }

    private function complete(Request $request, mixed $state): RedirectResponse
    {
        $portal = $this->portal($request);
        $request->session()->forget("pfa.{$portal}_pending");
        $state = PortalSession::current($portal, $state, $request->routeIs('postfixadmin.*.mfa.confirm'));
        abort_if($state === null, 403);
        $request->session()->regenerate(true);
        $request->session()->put("pfa.$portal", $state);

        return redirect()->route("postfixadmin.$portal.main");
    }
}
