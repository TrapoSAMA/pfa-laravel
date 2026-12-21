<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;
use App\Support\Pfa\AdminApiAccess;
use App\Support\PostfixAdmin;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminApiTest extends TestCase
{
    private string $audit;

    protected function setUp(): void
    {
        parent::setUp();
        global $CONF;
        $file = tempnam(sys_get_temp_dir(), 'api-test-');
        register_shutdown_function(static fn () => unlink($file));
        $this->audit = $file.'.audit';
        config(['logging.channels.api_audit' => ['driver' => 'single', 'path' => $this->audit]]);
        register_shutdown_function(static fn () => is_file($file.'.audit') && unlink($file.'.audit'));
        config(['postfixadmin.configured' => true, 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        require_once base_path('pfa-config/config.inc.php');
        $CONF = array_replace($CONF, [
            'configured' => true, 'database_type' => 'sqlite', 'database_name' => $file,
            'database_prefix' => 'test_', 'database_tables' => ['admin_api_tokens' => 'keys_api'],
            'api_enabled' => false,
        ]);
        app(PostfixAdmin::class)->labels('en');
        ob_start();
        try {
            $ok = require base_path('scripts/pfa-schema.php');
        } finally {
            $output = ob_get_clean();
        }
        self::assertTrue($ok, (string) $output);
    }

    public function test_only_active_admin_bearer_tokens_can_read_identity(): void
    {
        global $CONF;
        $url = 'https://localhost/api/v1/me';
        $this->get($url)->assertNotFound()->assertJsonStructure(['message']);
        $CONF['api_enabled'] = true;
        $this->get('http://localhost/api/v1/me')->assertForbidden();
        $this->get($url)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        db_connect()->exec("UPDATE test_config SET value = '1860' WHERE name = 'version'");
        $this->get($url)->assertStatus(503);
        ob_start();
        try {
            self::assertTrue(_do_upgrade(1860));
        } finally {
            ob_end_clean();
        }
        self::assertSame(1862, check_db_version(false));
        $this->withToken('invalid')->get($url)->assertUnauthorized();

        db_insert('admin', ['username' => 'admin-test', 'password' => 'unused'], throw_exceptions: true);
        $admin = ApiAdmin::findOrFail('admin-test');
        $wrongOwner = $admin->createToken('wrong-owner');
        $wrongOwner->accessToken->forceFill(['tokenable_type' => 'mailbox'])->save();
        $this->withToken($wrongOwner->plainTextToken)->get($url)->assertUnauthorized();
        $expired = $admin->createToken('expired', [], now()->subMinute());
        $this->withToken($expired->plainTextToken)->get($url)->assertUnauthorized();
        $token = $admin->createToken('test', [], now()->addHour());
        self::assertSame(hash('sha256', explode('|', $token->plainTextToken)[1]), db_connect()->query("SELECT token FROM test_keys_api WHERE name = 'test'")->fetchColumn());
        $this->withToken($token->plainTextToken)->get($url)->assertOk()->assertExactJson(['username' => 'admin-test']);
        self::assertNotNull($token->accessToken->fresh()->last_used_at);
        $this->app['auth']->forgetGuards();
        db_connect()->exec('UPDATE test_admin SET active = 0');
        $this->get($url)->assertUnauthorized();
        db_connect()->exec('UPDATE test_admin SET active = 1');
        $token->accessToken->delete();
        $this->get($url)->assertUnauthorized();
    }

    public function test_permissions_follow_assignments_and_role_without_reissuing_tokens(): void
    {
        global $CONF;
        $CONF['api_enabled'] = true;
        $url = 'https://localhost/api/v1/me/permissions';
        $this->get($url)->assertUnauthorized();
        db_insert('admin', ['username' => 'tester', 'password' => 'unused'], throw_exceptions: true);
        foreach (['allowed.test', 'other.test', 'backup.test', 'disabled.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual',
                'active' => (int) ($domain !== 'disabled.test'), 'backupmx' => (int) ($domain === 'backup.test')], throw_exceptions: true);
            if ($domain !== 'other.test') {
                db_insert('domain_admins', ['username' => 'tester', 'domain' => $domain], ['created'], true);
            }
        }
        $admin = ApiAdmin::findOrFail('tester');
        $token = $admin->createToken('scoped', ['domains:read', 'aliases:update', 'admins:delete', 'bogus']);
        $this->withToken($token->plainTextToken)->get($url.'?domain=other.test&superadmin=1')->assertOk()
            ->assertExactJson(['abilities' => ['domains:read', 'aliases:update'], 'domains' => ['allowed.test']]);
        $access = new AdminApiAccess($admin->withAccessToken($token->accessToken));
        self::assertTrue($access->allows('aliases:update', 'allowed.test'));
        self::assertFalse($access->allows('aliases:update', 'other.test'));
        self::assertFalse($access->allows('aliases:update'));
        self::assertFalse($access->allows('admins:delete'));
        self::assertFalse($access->allows('aliases:delete', 'allowed.test'));
        db_connect()->exec("UPDATE test_domain_admins SET active = 0 WHERE domain = 'allowed.test'");
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk()->assertJsonPath('domains', []);
        self::assertFalse($access->allows('aliases:update', 'allowed.test'));
        db_connect()->exec('UPDATE test_admin SET superadmin = 1');
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk()->assertExactJson([
            'abilities' => ['domains:read', 'aliases:update', 'admins:delete'],
            'domains' => ['allowed.test', 'backup.test', 'disabled.test', 'other.test'],
        ]);
        self::assertTrue($access->allows('admins:delete'));
        self::assertFalse($access->allows('aliases:delete', 'other.test'));
        db_connect()->exec('UPDATE test_admin SET superadmin = 0');
        db_insert('domain_admins', ['username' => 'tester', 'domain' => 'ALL'], ['created'], true);
        db_insert('domain_admins', ['username' => 'tester', 'domain' => 'other.test'], ['created'], true);
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk()->assertExactJson([
            'abilities' => ['domains:read', 'aliases:update'], 'domains' => ['other.test'],
        ]);
        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('none', [])->plainTextToken)->get($url)
            ->assertOk()->assertExactJson(['abilities' => [], 'domains' => []]);
        $all = $admin->createToken('all', ['*']);
        $access = new AdminApiAccess($admin->withAccessToken($all->accessToken));
        self::assertFalse($access->allows('admins:read'));
        self::assertFalse($access->allows('unknown', 'other.test'));
        self::assertTrue($access->allows('mailboxes:create', 'other.test'));
        self::assertFalse($access->allows('mailboxes:create', 'allowed.test'));
    }

    public function test_personal_token_management_is_scoped_and_rotates_secrets(): void
    {
        global $CONF;
        $this->withoutVite();
        $url = 'https://localhost/api-tokens.php';
        db_insert('admin', ['username' => 'owner', 'password' => 'unused'], throw_exceptions: true);
        db_insert('admin', ['username' => 'global', 'password' => 'unused', 'superadmin' => true], throw_exceptions: true);
        $this->get($url)->assertRedirect();
        $this->withPortalSession(['pfa.admin.username' => 'owner', 'pfa.language' => 'es']);
        $this->get($url)->assertNotFound();
        $CONF['api_enabled'] = true;
        $this->get('http://localhost/api-tokens.php')->assertForbidden();
        $this->get($url)->assertOk()->assertSee('Tokens API')->assertSee('ti-key')
            ->assertSee('domains:read')->assertDontSee('admins:read')->assertDontSee('domains:update');
        $CONF['api_issuance_limit'] = 30;
        $form = ['form_id' => $this->get($url)->viewData('formId'), 'name' => 'Monitor <site>', 'action' => 'create', 'days' => 10, 'abilities' => ['domains:read']];
        foreach ([['name' => ' '], ['days' => 0], ['days' => 91], ['abilities' => []], ['abilities' => ['*']], ['abilities' => ['admins:read']], ['abilities' => [['domains:read']]]] as $bad) {
            $this->post($url, $bad + $form)->assertStatus(422);
        }
        $this->assertSame(0, AdminAccessToken::count());
        $this->post($url, ['username' => 'global', 'allowed_ips' => ''] + $form)->assertStatus(303)->assertRedirect($url);
        $this->post($url, $form)->assertStatus(303);
        $response = $this->get($url)->assertOk()->assertSee('Monitor <site>');
        $secret = $response->viewData('secret');
        self::assertNotEmpty($secret);
        $response->assertSee($secret)->assertHeader('Cache-Control', 'no-store, private');
        $token = AdminAccessToken::sole();
        self::assertSame('owner', $token->tokenable_id);
        self::assertSame(['domains:read'], $token->abilities);
        self::assertSame(10, (int) round(now()->diffInDays($token->expires_at)));
        for ($refresh = 0; $refresh < 3; $refresh++) {
            $this->get($url)->assertOk()->assertDontSee($secret)->assertDontSee($token->token);
        }
        $this->post($url, $form)->assertStatus(303);
        $this->get($url)->assertDontSee($secret);
        self::assertSame(1, AdminAccessToken::count());
        $this->withPortalSession(['pfa.admin.username' => 'global']);
        $this->get($url)->assertOk()->assertSee('admins:read')->assertDontSee('Monitor');
        $rotate = ['id' => $token->id, 'days' => 30, 'action' => 'renew'];
        $this->post($url, $rotate)->assertNotFound();
        $this->post($url, ['action' => 'revoke'] + $rotate)->assertNotFound();
        $this->withPortalSession(['pfa.admin.username' => 'owner']);
        $this->post($url, ['days' => 100] + $rotate)->assertStatus(422);
        $this->assertNotNull($token->fresh());
        $this->post($url, $rotate)->assertStatus(303)->assertRedirect($url);
        $new = $this->get($url)->assertOk()->viewData('secret');
        self::assertNotEmpty($new);
        $this->get($url)->assertDontSee($new);
        self::assertSame(1, AdminAccessToken::count());
        self::assertNotSame($secret, $new);
        self::assertNull(AdminAccessToken::findToken($secret));
        $replacement = AdminAccessToken::findToken($new);
        self::assertSame(['domains:read'], $replacement->abilities);
        $this->post($url, ['action' => 'revoke', 'id' => $replacement->id])->assertRedirect();
        self::assertNull(AdminAccessToken::findToken($new));
    }

    public function test_totp_and_networks_are_enforced_and_audit_omits_secrets(): void
    {
        global $CONF;
        $this->withoutVite();
        $CONF['api_enabled'] = true;
        $CONF['totp'] = 'YES';
        $otp = TOTP::create();
        db_insert('admin', ['username' => 'secure', 'password' => 'unused', 'totp_secret' => $otp->getSecret()], throw_exceptions: true);
        $this->withPortalSession(['pfa.admin.username' => 'secure']);
        $url = 'https://localhost/api-tokens.php';
        $form = ['action' => 'create', 'name' => 'hidden-test-name', 'days' => 30, 'abilities' => ['domains:read'],
            'form_id' => $this->get($url)->assertOk()->assertSee('token-totp')->viewData('formId'),
            'allowed_ips' => '192.0.2.0/24, 2001:db8::/48'];
        $this->post($url, $form)->assertStatus(422);
        $this->post($url, ['fTOTP_code' => 'invalid-secret'] + $form)->assertStatus(422);
        $this->post($url, ['fTOTP_code' => $otp->now(), 'allowed_ips' => '::1/129'] + $form)->assertStatus(422);
        self::assertSame(0, AdminAccessToken::count());
        $this->post($url, ['fTOTP_code' => $otp->now()] + $form)->assertStatus(303);
        $secret = $this->get($url)->viewData('secret');
        $token = AdminAccessToken::sole();
        $renew = ['action' => 'renew', 'id' => $token->id, 'days' => 7];
        $this->post($url, $renew)->assertStatus(422);
        $this->post($url, $renew)->assertStatus(429)->assertHeader('Retry-After');
        $this->travel(61)->seconds();
        $this->post($url, ['fTOTP_code' => $otp->now()] + $renew)->assertStatus(303);
        $new = $this->get($url)->viewData('secret');
        self::assertNull(AdminAccessToken::findToken($secret));
        $token = AdminAccessToken::sole();
        self::assertSame('192.0.2.0/24,2001:db8::/48', $token->allowed_ips);
        $api = 'https://localhost/api/v1/me';
        $this->withToken($new)->withHeader('X-Forwarded-For', '192.0.2.1')->get($api)->assertForbidden();
        self::assertNull($token->fresh()->last_used_at);
        foreach (['192.0.2.18', '2001:db8::12'] as $ip) {
            $this->app['auth']->forgetGuards();
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($api)->assertOk();
        }
        $this->post($url, ['action' => 'revoke', 'id' => $token->id, 'fTOTP_code' => ''])->assertStatus(303);
        self::assertSame(0, AdminAccessToken::count());
        $audit = file_get_contents($this->audit);
        foreach (['token.create', 'token.renew', 'token.revoke', 'api.v1.me', '403', '429', 'secure'] as $entry) {
            self::assertStringContainsString($entry, $audit);
        }
        foreach ([$secret, $new, $token->token, 'hidden-test-name', 'invalid-secret', $otp->getSecret()] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $audit);
        }
    }

    public function test_per_token_ip_and_global_limits_expire(): void
    {
        global $CONF;
        $CONF['api_enabled'] = true;
        $CONF['api_rate_limit'] = 1;
        $CONF['api_ip_rate_limit'] = 2;
        $CONF['api_global_rate_limit'] = 3;
        $url = 'https://localhost/api/v1/me';
        db_insert('admin', ['username' => 'limited', 'password' => 'unused'], throw_exceptions: true);
        $admin = ApiAdmin::findOrFail('limited');
        $one = $admin->createToken('one')->plainTextToken;
        $two = $admin->createToken('two')->plainTextToken;
        $this->withToken($one)->get($url)->assertOk();
        $this->get($url)->assertStatus(429)->assertHeader('Retry-After');
        $this->app['auth']->forgetGuards();
        $this->withToken($two)->get($url)->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.4'])->get($url)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.5'])->get($url)->assertStatus(429);
        $this->travel(61)->seconds();
        $this->get($url)->assertOk();
    }

    public function test_invalid_requests_are_limited_before_authentication(): void
    {
        global $CONF;
        $CONF['api_enabled'] = true;
        $url = 'https://localhost/api/v1/me';
        for ($i = 0; $i < 10; $i++) {
            $this->withToken('invalid')->get($url)->assertUnauthorized();
        }
        $this->get($url)->assertStatus(429)->assertHeader('Retry-After');
        $this->get($url)->assertStatus(429);
        self::assertSame(1, substr_count(file_get_contents($this->audit), '"status":429'));
        $this->travel(61)->seconds();
        $this->get($url)->assertUnauthorized();
    }
}
