<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\FetchmailOAuth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class FetchmailOAuthTest extends TestCase
{
    public function test_authorization_requests_offline_access_with_pkce(): void
    {
        $gmail = new FetchmailOAuth('client', 'secret', 'https://mail.example.test/oauth', 'google', 'https://oauth2.googleapis.com/token');
        $url = $gmail->authorizationUrl('owner@gmail.com', 'state', 'verifier');

        self::assertSame('accounts.google.com', parse_url($url, PHP_URL_HOST));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('offline', $query['access_type']);
        self::assertSame('owner@gmail.com', $query['login_hint']);
        self::assertSame('state', $query['state']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(rtrim(strtr(base64_encode(hash('sha256', 'verifier', true)), '+/', '-_'), '='), $query['code_challenge']);
        self::assertArrayNotHasKey('client_secret', $query);
    }

    public function test_exchange_requires_the_verified_account_requested_by_the_rule(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'access', 'refresh_token' => 'refresh']),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => 'Owner@gmail.com', 'email_verified' => true]),
        ]);
        $gmail = new FetchmailOAuth('client', 'secret', 'https://mail.example.test/oauth', 'google', 'https://oauth2.googleapis.com/token');

        self::assertSame(['access_token' => 'access', 'refresh_token' => 'refresh'], $gmail->exchange('code', 'verifier', 'owner@gmail.com'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['code_verifier'] === 'verifier');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://openidconnect.googleapis.com/v1/userinfo'
            && $request->hasHeader('Authorization', 'Bearer access'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The authorized Google account does not match the rule.');
        $gmail->exchange('code', 'verifier', 'other@gmail.com');
    }
}
