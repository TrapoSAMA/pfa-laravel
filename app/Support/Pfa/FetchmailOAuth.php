<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class FetchmailOAuth
{
    private const AUTHORIZE = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const MICROSOFT = 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize';

    private const USER_INFO = 'https://openidconnect.googleapis.com/v1/userinfo';

    public function __construct(
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
        private readonly string $callback,
        private readonly string $provider,
        private readonly string $tokenUrl,
    ) {}

    public function authorizationUrl(string $email, string $state, string $verifier): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return ($this->provider === 'google' ? self::AUTHORIZE : self::MICROSOFT).'?'.http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->callback,
            'response_type' => 'code',
            'scope' => $this->provider === 'google' ? 'openid email https://mail.google.com/' : 'offline_access https://outlook.office.com/IMAP.AccessAsUser.All',
            'access_type' => $this->provider === 'google' ? 'offline' : null,
            'prompt' => 'consent',
            'login_hint' => $email,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token: string, refresh_token: string} */
    public function exchange(
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $verifier,
        string $email,
    ): array {
        $tokens = Http::asForm()->acceptJson()->withoutRedirecting()->timeout(10)->post($this->tokenUrl, [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->callback,
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $access = $tokens->json('access_token');
        $refresh = $tokens->json('refresh_token');
        if (!$tokens->ok() || !is_string($access) || $access === '' || !is_string($refresh) || $refresh === '') {
            throw new RuntimeException('Provider did not grant offline mail access.');
        }

        if ($this->provider === 'microsoft') {
            // The delegated IMAP login must succeed for this exact mailbox.
            return ['access_token' => $access, 'refresh_token' => $refresh];
        }

        $account = Http::acceptJson()->withoutRedirecting()->timeout(10)->withToken($access)->get(self::USER_INFO);
        $authorizedEmail = $account->json('email');
        if (!$account->ok() || $account->json('email_verified') !== true
            || !is_string($authorizedEmail) || strcasecmp($authorizedEmail, $email) !== 0) {
            throw new RuntimeException('The authorized Google account does not match the rule.');
        }

        return ['access_token' => $access, 'refresh_token' => $refresh];
    }

    public function checkMailbox(array $rule, #[\SensitiveParameter] string $access): bool
    {
        $curl = curl_init('imaps://'.$rule['src_server'].':993/');
        curl_setopt_array($curl, [
            CURLOPT_USERNAME => $rule['src_user'],
            CURLOPT_XOAUTH2_BEARER => $access,
            CURLOPT_LOGIN_OPTIONS => 'AUTH=XOAUTH2',
            CURLOPT_CUSTOMREQUEST => 'NOOP',
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);

        return curl_exec($curl) !== false;
    }
}
