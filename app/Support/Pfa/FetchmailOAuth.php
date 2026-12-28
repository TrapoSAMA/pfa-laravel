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

    public static function checkMailbox(#[\SensitiveParameter] array $rule, #[\SensitiveParameter] string $access): bool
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

    public static function passwordKey(string $path): string
    {
        if (!extension_loaded('sodium')) {
            throw new RuntimeException('Fetchmail password encryption requires PHP sodium');
        }
        $key = str_starts_with($path, '/') && is_file($path) ? @file_get_contents($path, length: 33) : false;
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Fetchmail requires a readable 32-byte password key file');
        }

        return $key;
    }

    public static function encodePassword(#[\SensitiveParameter] string $password, string $keyFile): string
    {
        $key = self::passwordKey($keyFile);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $encoded = 'enc:v1:' . base64_encode($nonce . sodium_crypto_secretbox($password, $nonce, $key));
        if (strlen($encoded) > 255) {
            throw new RuntimeException('Encrypted Fetchmail password exceeds the database field limit');
        }

        return $encoded;
    }

    public static function decodePassword(#[\SensitiveParameter] string $stored, string $keyFile): string
    {
        if (!str_starts_with($stored, 'enc:v1:')) {
            $password = base64_decode($stored, true);
        } else {
            $key = self::passwordKey($keyFile);
            $payload = base64_decode(substr($stored, 7), true);
            if ($payload === false || strlen($payload) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
                throw new RuntimeException('Invalid encrypted Fetchmail password');
            }
            $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $password = sodium_crypto_secretbox_open(substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
        }
        if ($password === false) {
            throw new RuntimeException('Cannot decode Fetchmail password');
        }

        return $password;
    }

    public static function oauthProvider(#[\SensitiveParameter] array $rule): ?string
    {
        if (strtoupper($rule['protocol'] ?? '') !== 'IMAP' || !FetchmailTransport::enabled($rule['usessl'] ?? false)
            || (string) ($rule['src_port'] ?? '') !== '993') {
            return null;
        }

        return match (strtolower($rule['src_server'] ?? '')) {
            'imap.gmail.com', 'imap.googlemail.com' => 'google',
            'outlook.office365.com' => 'microsoft',
            default => null,
        };
    }

    public static function oauthSettings(string $file, string $provider): array
    {
        if (!str_starts_with($file, '/')) {
            throw new RuntimeException('An absolute OAuth configuration path is required');
        }
        $config = json_decode((string) @file_get_contents($file), true);
        $client = $config[$provider] ?? [];
        $dir = $config['token_dir'] ?? '';
        if (!is_string($dir) || !str_starts_with($dir, '/') || !is_dir($dir) || !is_writable($dir)
            || !is_string($client['client_id'] ?? null) || empty($client['client_id'])
            || !is_string($client['client_secret'] ?? null) || empty($client['client_secret'])
            || !is_string($config['callback'] ?? null) || !str_starts_with($config['callback'], 'https://')) {
            throw new RuntimeException('Check the Fetchmail OAuth configuration');
        }

        return [
            'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'],
            'callback' => $config['callback'], 'token_dir' => $dir,
            'token' => $provider === 'google' ? 'https://oauth2.googleapis.com/token'
                : 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
        ];
    }

    public static function oauthPath(#[\SensitiveParameter] array $client, #[\SensitiveParameter] array $rule): string
    {
        if (!preg_match('/^oauth:[a-f0-9]{48}$/D', $rule['src_password'])) {
            throw new RuntimeException('OAuth authorization required');
        }

        return $client['token_dir'] . '/' . substr($rule['src_password'], 6);
    }

    public static function storeRefresh(#[\SensitiveParameter] array $client, #[\SensitiveParameter] array $rule, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $refresh): void
    {
        $path = self::oauthPath($client, $rule);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $data = json_encode([$rule['id'], $rule['src_server'], $rule['src_user'], $rule['mailbox'], $refresh], JSON_THROW_ON_ERROR);
        $blob = $nonce . sodium_crypto_secretbox($data, $nonce, $key);
        $tmp = $path . '.' . bin2hex(random_bytes(12));
        if (@file_put_contents($tmp, $blob) !== strlen($blob) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot store OAuth credentials');
        }
    }

    public static function readRefresh(#[\SensitiveParameter] array $client, #[\SensitiveParameter] array $rule, #[\SensitiveParameter] string $key): string
    {
        $blob = (string) @file_get_contents(self::oauthPath($client, $rule));
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $data = strlen($blob) > $n ? sodium_crypto_secretbox_open(substr($blob, $n), substr($blob, 0, $n), $key) : false;
        $saved = json_decode((string) $data, true);
        if (!$saved || (string) $saved[0] !== (string) $rule['id'] || $saved[1] !== $rule['src_server']
            || $saved[2] !== $rule['src_user'] || $saved[3] !== $rule['mailbox']) {
            throw new RuntimeException('OAuth authorization required');
        }

        return $saved[4];
    }

    /** @return array{string, int} Access token on success, safe diagnostic on failure. */
    public static function renew(#[\SensitiveParameter] array $settings, #[\SensitiveParameter] array $rule, string $provider, bool $polling): array
    {
        $client = self::oauthSettings($settings['oauth_file'], $provider);
        $key = self::passwordKey($settings['password_key_file']);
        $refresh = self::readRefresh($client, $rule, $key);
        $curl = curl_init($client['token']);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
                'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'],
            ]),
        ]);
        $response = json_decode((string) curl_exec($curl), true);
        if (($response['error'] ?? '') === 'invalid_grant') {
            if ($polling) {
                @unlink(self::oauthPath($client, $rule));
            }
            return ['OAuth authorization required', 3];
        }
        $access = $response['access_token'] ?? null;
        if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || !is_string($access) || $access === '') {
            return ['OAuth renewal failed', 2];
        }
        if (is_string($response['refresh_token'] ?? null) && $response['refresh_token'] !== '') {
            self::storeRefresh($client, $rule, $key, $response['refresh_token']);
        }

        return [$access, 0];
    }
}
