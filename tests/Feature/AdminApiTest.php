<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;
use App\Support\Pfa\AdminApiAccess;
use App\Support\Pfa\AdminTokens;
use App\Support\Pfa\ApiResources;
use App\Support\Pfa\Config;
use App\Support\PostfixAdmin;
use Illuminate\Support\Facades\Cache;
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

    public function test_public_index_checks_availability_without_granting_access(): void
    {
        global $CONF;
        $base = 'https://localhost:8443/api/v1';
        $this->get($base)->assertNotFound();
        $CONF['api_enabled'] = true;
        $this->get('http://localhost/api/v1')->assertForbidden();
        $this->get($base)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
            'name' => 'PostfixAdmin API', 'version' => 'v1', 'status' => 'ok',
            'authentication' => 'Bearer', 'documentation' => 'https://localhost:8443/api-docs',
        ]);
        $this->get($base.'/')->assertOk();
        $this->get($base.'/me')->assertUnauthorized();
        $this->get($base.'/domains')->assertUnauthorized();
        self::assertStringContainsString('api.v1.index', (string) file_get_contents($this->audit));
        db_connect()->exec("UPDATE test_config SET value = '1860' WHERE name = 'version'");
        $this->get($base)->assertStatus(503);
    }

    public function test_public_index_obeys_ip_budget(): void
    {
        global $CONF;
        $CONF['api_enabled'] = true;
        $CONF['api_ip_rate_limit'] = 1;
        $this->get('https://localhost/api/v1')->assertOk();
        $this->get('https://localhost/api/v1')->assertStatus(429)->assertHeader('Retry-After');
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
        self::assertSame(schema_target_revision(), check_db_version(false));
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

    public function test_token_cap_rotation_and_revoke_all_are_scoped_to_the_signed_in_owner(): void
    {
        global $CONF;
        $this->withoutVite();
        $this->resourceFixture();
        $CONF['api_max_tokens'] = 1;
        $url = 'https://localhost/api-tokens.php';
        $this->withPortalSession(['pfa.admin.username' => 'actor', 'pfa.language' => 'es']);
        $id = AdminAccessToken::sole()->id;
        db_insert('admin', ['username' => 'other', 'password' => 'unused'], throw_exceptions: true);
        ApiAdmin::findOrFail('other')->createToken('other');
        $form = ['action' => 'create', 'days' => 30, 'name' => 'fixture', 'abilities' => ['domains:read'],
            'form_id' => $this->get($url)->assertSee('Revocar todos los tokens')->viewData('formId')];
        $this->post($url, $form)->assertStatus(422)->assertSee('límite de tokens');
        $this->post($url, ['action' => 'renew', 'days' => 7, 'id' => $id])->assertStatus(303);
        self::assertNull(AdminAccessToken::find($id));
        self::assertSame(2, AdminAccessToken::count());
        $this->post($url, ['action' => 'revoke_all', 'username' => 'other'])->assertStatus(303);
        self::assertSame('other', AdminAccessToken::sole()->tokenable_id);
        $this->get($url)->assertDontSee('issued-token');
        self::assertStringContainsString('token.revoke_all', (string) file_get_contents($this->audit));
    }

    public function test_idle_expiry_and_cleanup_exclude_recent_activity(): void
    {
        global $CONF;
        $base = $this->resourceFixture();
        $CONF['api_idle_days'] = 7;
        $owner = ApiAdmin::findOrFail('actor');
        $active = $owner->createToken('active', [], now()->addDays(30));
        $owner->createToken('short', [], now()->addDay());
        $this->travel(5)->days();
        $this->withToken($active->plainTextToken)->get($base.'/me')->assertOk();
        $this->travel(3)->days();
        $this->app['auth']->forgetGuards();
        self::assertSame(2, AdminAccessToken::count());
        $lock = Cache::lock('pfa-api-prune', 3600);
        self::assertTrue($lock->get());
        try {
            $this->get($base)->assertOk();
            self::assertSame(2, AdminAccessToken::count());
        } finally {
            $lock->release();
        }
        $this->get($base)->assertOk();
        self::assertSame('active', AdminAccessToken::sole()->name);
        $this->travel(8)->days();
        $this->get($base.'/me')->assertUnauthorized();
    }

    public function test_cleanup_waits_for_traffic_and_filters_expired_keys_between_runs(): void
    {
        global $CONF;
        $this->withoutVite();
        $base = $this->resourceFixture();
        $this->get($base)->assertOk();
        db_insert('admin', ['username' => 'other', 'password' => 'unused'], throw_exceptions: true);
        $other = ApiAdmin::findOrFail('other');
        $other->createToken('old', [], now()->addMinute());
        $other->createToken('live', [], now()->addDay());
        $this->travel(59)->minutes();
        $this->withPortalSession(['pfa.admin.username' => 'other']);
        $page = 'https://localhost/api-tokens.php';
        $this->get($page)->assertOk()->assertSee('live')->assertDontSee('>old<', false);
        self::assertSame(3, AdminAccessToken::count());
        $this->travel(2)->minutes();
        self::assertSame(3, AdminAccessToken::count());
        $this->get($base)->assertOk();
        self::assertSame(2, AdminAccessToken::count());

        $CONF['api_cleanup_interval_minutes'] = 5;
        $this->get($page)->assertOk();
        $other->createToken('old2', [], now()->addMinute());
        $this->travel(4)->minutes();
        $this->get($base)->assertOk();
        self::assertSame(3, AdminAccessToken::count());
        $this->travel(2)->minutes();
        $this->get($page)->assertOk();
        self::assertSame(2, AdminAccessToken::count());
    }

    public function test_scheduler_removes_expired_tokens_without_web_traffic(): void
    {
        $this->resourceFixture();
        $this->travel(91)->days();
        self::assertSame(1, AdminAccessToken::count());
        $this->artisan('pfa:api-token-cleanup')->assertSuccessful();
        self::assertSame(0, AdminAccessToken::count());
        self::assertTrue(Cache::has('pfa-api:cleanup:60'));
    }

    public function test_scheduled_cleanup_preserves_loaded_portal_labels(): void
    {
        $this->resourceFixture();
        $labels = app(PostfixAdmin::class)->labels('es');
        $this->travel(91)->days();
        AdminTokens::pruneIfDue();
        self::assertSame(0, AdminAccessToken::count());
        self::assertSame($labels['pMenu_api_tokens'], Config::lang('pMenu_api_tokens'));
    }

    public function test_api_body_and_delete_budgets_and_optional_docs(): void
    {
        global $CONF;
        $base = $this->resourceFixture();
        $CONF['api_delete_limit'] = 1;
        $CONF['api_max_request_bytes'] = 16;
        $this->postJson($base.'/aliases', ['address' => 'large@allowed.test'])->assertStatus(413);
        $this->deleteJson($base.'/aliases/missing@allowed.test')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $next = ApiAdmin::findOrFail('actor')->createToken('second', ['*']);
        $this->withToken($next->plainTextToken)->deleteJson($base.'/aliases/missing@allowed.test')->assertStatus(429);
        $CONF['api_docs_enabled'] = false;
        $this->get($base)->assertOk()->assertJsonPath('documentation', null);
        $this->withoutVite();
        $this->withPortalSession(['pfa.admin.username' => 'actor']);
        $this->get('https://localhost/api-docs')->assertNotFound();
        $this->get('https://localhost/openapi.json')->assertNotFound();
        $this->get('https://localhost/api-tokens.php')->assertOk()->assertDontSee('Swagger UI');
    }

    public function test_mandatory_totp_requires_enrollment_but_allows_revocation(): void
    {
        global $CONF;
        $this->withoutVite();
        $this->resourceFixture();
        $CONF['api_require_totp'] = true;
        $url = 'https://localhost/api-tokens.php';
        $this->withPortalSession(['pfa.admin.username' => 'actor']);
        $id = AdminAccessToken::sole()->id;
        $this->post($url, ['action' => 'renew', 'days' => 7, 'id' => $id, 'fTOTP_code' => '123456'])->assertStatus(422);
        self::assertSame($id, AdminAccessToken::sole()->id);
        $this->post($url, ['action' => 'revoke', 'id' => $id])->assertStatus(303);
        self::assertSame(0, AdminAccessToken::count());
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
        Config::write('totp', 'YES');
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
        $this->get($url)->assertOk()->assertSee('IP 2001:db8::12');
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

    private function resourceFixture(bool $global = false, array $abilities = ['*']): string
    {
        global $CONF;
        $CONF = array_replace($CONF, [
            'api_enabled' => true, 'api_auth_failure_limit' => 50, 'vacation' => 'YES', 'vacation_control_admin' => 'YES',
            'vacation_domain' => 'reply.example.test', 'fetchmail' => 'YES', 'alias_domain' => 'YES', 'logging' => true,
            'quota' => 'YES', 'emailcheck_resolve_domain' => false, 'encrypt' => 'php_crypt:SHA512', 'domain_path' => 'YES',
            'domain_in_mailbox' => 'NO', 'language_hook' => '', 'default_aliases' => [],
        ]);
        app(PostfixAdmin::class)->labels('en');
        foreach (['allowed.test', 'second.test', 'outside.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual', 'mailboxes' => 20, 'aliases' => 20, 'maxquota' => 100], throw_exceptions: true);
        }
        db_insert('admin', ['username' => 'actor', 'password' => 'private-hash', 'superadmin' => $global], throw_exceptions: true);
        foreach (['allowed.test', 'second.test'] as $domain) {
            db_insert('domain_admins', ['username' => 'actor', 'domain' => $domain], ['created'], true);
        }
        $this->withToken(ApiAdmin::findOrFail('actor')->createToken('fixture', $abilities)->plainTextToken);

        return 'https://localhost/api/v1';
    }

    public function test_resource_permissions_and_scope(): void
    {
        $api = $this->resourceFixture(false, ['domains:read', 'mailboxes:read', 'aliases:read']);
        $this->getJson("$api/domains")->assertOk()->assertJsonCount(2, 'data')->assertDontSee('outside.test');
        $this->getJson("$api/domains?limit=1&offset=1")->assertOk()->assertJsonPath('data.0.domain', 'second.test');
        $this->getJson("$api/domains/outside.test")->assertNotFound();
        $this->getJson("$api/domains/allowed.test")->assertOk()->assertJsonPath('data.domain', 'allowed.test');
        $this->getJson("$api/admins")->assertForbidden();
        $this->getJson("$api/quotas")->assertForbidden();
        $this->postJson("$api/aliases", ['address' => 'a@allowed.test', 'goto' => ['x@allowed.test']])->assertForbidden();
        $this->deleteJson("$api/domains/allowed.test")->assertForbidden();
        $this->getJson("$api/domains?limit=200")->assertStatus(422);
        self::assertSame(0, (int) db_connect()->query('SELECT COUNT(*) FROM test_alias')->fetchColumn());
    }

    public function test_resource_global_writes_and_safe_projection(): void
    {
        $api = $this->resourceFixture(true);
        $this->getJson("$api/admins")->assertOk()->assertDontSee('private-hash');
        $this->postJson("$api/domains", ['domain' => 'new.test', 'default_aliases' => 0])->assertCreated();
        $this->patchJson("$api/domains/new.test", ['description' => 'New'])->assertOk();
        $this->getJson("$api/domains/new.test")->assertJsonPath('data.description', 'New');
        $this->postJson("$api/admins", ['username' => 'new@new.test', 'password' => 'Test-Password-123!', 'domains' => ['new.test']])->assertCreated();
        $this->patchJson("$api/admins/new@new.test", ['active' => false])->assertOk();
        $this->getJson("$api/admins/new@new.test")->assertOk()->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.totp_secret');
        $this->deleteJson("$api/admins/new@new.test")->assertOk();
        $this->deleteJson("$api/domains/new.test")->assertOk();
    }

    public function test_mailbox_cleanup_preview_and_partial_delete(): void
    {
        $api = $this->resourceFixture();
        $id = 'owner@allowed.test';
        $this->postJson("$api/mailboxes", ['username' => $id, 'password' => 'Test-Password-123!', 'name' => 'Owner', 'quota' => 10, 'welcome_mail' => 0])->assertCreated();
        foreach (['a@allowed.test', 'b@allowed.test', 'private@outside.test'] as $source) {
            $this->seedAlias(['address' => $source, 'domain' => explode('@', $source)[1], 'goto' => $id]);
        }
        $url = "$api/mailboxes/$id";
        $preview = $this->getJson("$url?preview=delete")->assertOk()->assertDontSee('private@outside.test')
            ->assertJsonCount(2, 'data.routes')->json('data');
        $this->deleteJson("$url?keep[]=b@allowed.test")->assertStatus(422);
        $this->deleteJson("$url?revision=stale")->assertStatus(422);
        $this->deleteJson("$url?revision=".$preview['revision'].'&keep[]=b@allowed.test')->assertOk();
        $this->getJson("$api/aliases/a@allowed.test")->assertNotFound();
        $this->getJson("$api/aliases/b@allowed.test")->assertOk();
    }

    public function test_mailbox_cleanup_defaults_to_all_and_can_keep_every_route(): void
    {
        $api = $this->resourceFixture();
        foreach (['keep', 'clean'] as $name) {
            $id = "$name@allowed.test";
            $source = "list-$id";
            $this->postJson("$api/mailboxes", ['username' => $id, 'password' => 'Test-Password-123!', 'name' => 'Owner', 'quota' => 10, 'welcome_mail' => 0])->assertCreated();
            $this->seedAlias(['address' => $source, 'domain' => 'allowed.test', 'goto' => $id]);
            $this->deleteJson("$api/mailboxes/$id?cleanup=invalid")->assertStatus(422);
            $this->deleteJson("$api/mailboxes/$id".($name === 'keep' ? '?cleanup=false' : ''))->assertOk();
            $this->getJson("$api/aliases/$source")->assertStatus($name === 'keep' ? 200 : 404);
        }
    }

    public function test_mailbox_cleanup_respects_token_abilities(): void
    {
        $api = $this->resourceFixture(false, ['mailboxes:create', 'mailboxes:read', 'mailboxes:delete']);
        $id = 'owner@allowed.test';
        $this->postJson("$api/mailboxes", ['username' => $id, 'password' => 'Test-Password-123!', 'name' => 'Owner', 'quota' => 10, 'welcome_mail' => 0])->assertCreated();
        $this->seedAlias(['address' => 'team@allowed.test', 'domain' => 'allowed.test', 'goto' => $id]);
        $this->getJson("$api/mailboxes/$id?preview=delete")->assertOk()->assertJsonCount(0, 'data.routes');
        $this->deleteJson("$api/mailboxes/$id")->assertOk();
        self::assertNotNull(db_query_one('SELECT address FROM '.table_by_key('alias_base').' WHERE address = ?', ['team@allowed.test']));
    }

    public function test_resource_mailbox_alias_quota_and_logs(): void
    {
        $api = $this->resourceFixture();
        $values = ['password' => 'Test-Password-123!', 'quota' => 10, 'name' => 'Test', 'welcome_mail' => 0];
        $this->postJson("$api/mailboxes", ['username' => 'owner@outside.test'] + $values)->assertStatus(422);
        $this->postJson("$api/mailboxes", ['username' => 'owner@allowed.test'] + $values)->assertCreated();
        $this->getJson("$api/mailboxes")->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.password');
        $this->patchJson("$api/mailboxes/owner@allowed.test", ['name' => 'Changed'])->assertOk();
        $this->getJson("$api/quotas/owner@allowed.test")->assertOk()->assertJsonPath('data.quota', 10);
        $this->patchJson("$api/aliases/owner@allowed.test", ['goto' => ['target@allowed.test'], 'goto_mailbox' => false])->assertOk();
        $this->getJson("$api/aliases/owner@allowed.test")->assertOk()->assertJsonPath('data.goto', ['target@allowed.test'])->assertJsonPath('data.goto_mailbox', 0);
        $this->deleteJson("$api/aliases/owner@allowed.test")->assertNotFound();
        $this->getJson("$api/aliases")->assertJsonCount(0, 'data');
        $this->postJson("$api/aliases", ['address' => 'team@allowed.test', 'goto' => ['owner@allowed.test']])->assertCreated();
        $this->patchJson("$api/aliases/team@allowed.test", ['active' => false])->assertOk();
        $this->getJson("$api/aliases/team@allowed.test")->assertJsonPath('data.active', 0);
        $this->deleteJson("$api/aliases/team@allowed.test")->assertOk();
        $this->deleteJson("$api/mailboxes/owner@allowed.test")->assertOk();
        db_log('outside.test', 'edit_alias', 'private-log', 'actor');
        $this->getJson("$api/logs")->assertOk()->assertSee('allowed.test')->assertDontSee('private-log');
    }

    public function test_resource_domain_alias_both_ends(): void
    {
        $api = $this->resourceFixture();
        $this->postJson("$api/domain-aliases", ['alias_domain' => 'second.test', 'target_domain' => 'outside.test'])->assertForbidden();
        $this->postJson("$api/domain-aliases", ['alias_domain' => 'second.test', 'target_domain' => 'allowed.test', 'active' => true])->assertCreated();
        $this->getJson("$api/domain-aliases")->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson("$api/domain-aliases/second.test", ['active' => false])->assertOk();
        db_connect()->exec("UPDATE test_domain_admins SET active=0 WHERE domain='allowed.test'");
        $this->getJson("$api/domain-aliases")->assertJsonCount(0, 'data');
        $this->deleteJson("$api/domain-aliases/second.test")->assertNotFound();
        db_connect()->exec('UPDATE test_domain_admins SET active=1');
        $this->deleteJson("$api/domain-aliases/second.test")->assertOk();
    }

    public function test_resource_fetchmail_and_vacation(): void
    {
        $api = $this->resourceFixture();
        $user = 'owner@allowed.test';
        db_insert('mailbox', ['username' => $user, 'name' => 'Owner', 'local_part' => 'owner', 'domain' => 'allowed.test', 'password' => 'unused', 'maildir' => 'allowed.test/owner/'], throw_exceptions: true);
        $this->seedAlias(['address' => $user, 'domain' => 'allowed.test', 'goto' => $user]);
        $this->postJson("$api/fetchmail", ['mailbox' => $user, 'src_server' => 'pop.example.test', 'src_port' => '995', 'src_auth' => 'password', 'src_user' => 'demo', 'src_password' => 'private-secret', 'src_folder' => '', 'poll_time' => '10', 'fetchall' => '0', 'keep' => '0', 'protocol' => 'POP3', 'usessl' => '1', 'sslcertck' => '1', 'active' => '1'])->assertCreated();
        $job = $this->getJson("$api/fetchmail")->assertOk()->assertJsonMissingPath('data.0.src_password')->json('data.0.id');
        $this->patchJson("$api/fetchmail/$job", ['poll_time' => 20])->assertOk();
        $this->deleteJson("$api/fetchmail/$job")->assertOk();
        $values = ['email' => $user, 'subject' => 'Away', 'body' => 'See you', 'activeFrom' => now()->format('Y-m-d H:i:s'), 'activeUntil' => now()->addDay()->format('Y-m-d H:i:s')];
        $this->postJson("$api/vacation", $values)->assertCreated();
        $this->postJson("$api/vacation", $values)->assertStatus(422);
        $this->getJson("$api/vacation/$user")->assertJsonPath('data.subject', 'Away');
        $this->patchJson("$api/vacation/$user", ['subject' => 'Away longer'])->assertOk();
        $this->deleteJson("$api/vacation/$user")->assertOk();
        $this->getJson("$api/vacation")->assertJsonCount(0, 'data');
    }

    public function test_resource_scoped_writes_reject_hidden_targets_and_disabled_features(): void
    {
        global $CONF;
        $api = $this->resourceFixture();
        $this->seedAlias(['address' => 'x@outside.test', 'domain' => 'outside.test', 'goto' => 'y@outside.test']);
        db_insert('alias_domain', ['alias_domain' => 'second.test', 'target_domain' => 'outside.test'], throw_exceptions: true);
        $this->getJson("$api/domain-aliases")->assertJsonCount(0, 'data');
        $this->patchJson("$api/domain-aliases/second.test", ['target_domain' => 'allowed.test'])->assertNotFound();
        $this->getJson("$api/aliases/x@outside.test")->assertNotFound();
        $this->deleteJson("$api/aliases/x@outside.test")->assertNotFound();
        $this->patchJson("$api/aliases/x@outside.test", ['active' => false])->assertNotFound();
        $this->postJson("$api/aliases", ['address' => 'no@allowed.test', 'goto' => ['x@allowed.test'], 'domain' => 'outside.test'])->assertStatus(422);
        $this->postJson("$api/mailboxes", ['username' => 'owner@allowed.test', 'token' => 'injected'])->assertStatus(422);
        $this->getJson("$api/admins")->assertForbidden();
        $this->getJson("$api/domains?offset=bad")->assertStatus(422);
        $this->post("$api/aliases", ['address' => 'owner@allowed.test'])->assertStatus(415);
        $this->deleteJson("$api/quotas/x@allowed.test")->assertStatus(405);
        $this->getJson("$api/vacation/x@outside.test")->assertNotFound();
        $CONF['logging'] = false;
        $CONF['fetchmail'] = false;
        $this->getJson("$api/fetchmail")->assertForbidden();
        $this->getJson("$api/logs")->assertForbidden();
        self::assertSame(1, (int) db_connect()->query('SELECT COUNT(*) FROM test_alias WHERE active=1')->fetchColumn());
    }

    public function test_resource_service_rechecks_assignment_without_http(): void
    {
        $this->resourceFixture();
        $admin = ApiAdmin::findOrFail('actor');
        $access = new AdminApiAccess($admin->withAccessToken($admin->createToken('direct', ['aliases:create', 'aliases:read', 'aliases:delete'])->accessToken));
        $resources = app(ApiResources::class);
        $address = 'direct@allowed.test';
        self::assertTrue($resources->execute($access, 'aliases', 'create', null, ['address' => $address, 'goto' => ['user@allowed.test']])['saved']);
        self::assertSame($address, $resources->execute($access, 'aliases', 'read', $address, [])['address']);
        db_connect()->exec("UPDATE test_domain_admins SET active=0 WHERE domain='allowed.test'");
        self::assertSame([], $resources->execute($access, 'aliases', 'read', null, []));
        $this->expectException(\OutOfBoundsException::class);
        $resources->execute($access, 'aliases', 'delete', $address, []);
    }

    public function test_resource_documentation_requires_a_completed_admin_session_and_https(): void
    {
        global $CONF;
        $this->withoutVite();
        $base = 'https://localhost';
        $this->get("$base/api-docs")->assertRedirectToRoute('postfixadmin.admin.login');
        $this->resourceFixture(false, ['domains:read']);
        $this->get("$base/openapi.json")->assertRedirectToRoute('postfixadmin.admin.login');
        $this->withPortalSession(['pfa.admin.username' => 'actor']);
        $this->get('http://localhost/api-docs')->assertForbidden();
        $this->get("$base/api-tokens.php")->assertOk()->assertSee('/api-docs')
            ->assertSee("$base/api/v1")->assertSee('copy-api-url')->assertSee('js/api-tokens.js');
        $this->get("$base/api-docs")->assertOk()->assertSee('Swagger UI')->assertSee('/openapi.json')
            ->assertHeader('Cache-Control', 'no-store, private');
        foreach (['swagger-ui.css', 'swagger-ui-bundle.js'] as $file) {
            $this->get("$base/api-docs/$file")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        }
        $this->get("$base/api-docs/composer.json")->assertNotFound();
        $this->get("$base/openapi.json")->assertOk()->assertHeader('content-type', 'application/json');
        $CONF['api_enabled'] = false;
        foreach (['api-docs', 'api-docs/swagger-ui.css', 'openapi.json'] as $path) {
            $this->get("$base/$path")->assertNotFound();
        }
    }

    public function test_resource_openapi_contract_matches_methods_paths_and_abilities(): void
    {
        $doc = json_decode(file_get_contents(base_path('DOCUMENTS/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([['Bearer' => []]], $doc['security']);
        self::assertSame('bearer', $doc['components']['securitySchemes']['Bearer']['scheme']);
        $expected = [];
        foreach (app('router')->getRoutes() as $route) {
            if ($route->uri() === 'api/v1') {
                $expected[] = 'GET /';

                continue;
            }
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $expected[] = $method.' '.substr($route->uri(), strlen('api/v1'));
            }
        }
        $actual = [];
        $ids = [];
        foreach ($doc['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $actual[] = strtoupper($method).' '.$path;
                $ids[] = $operation['operationId'];
                if ($path === '/') {
                    self::assertSame([], $operation['security']);
                } else {
                    self::assertArrayNotHasKey('security', $operation);
                }
                if ($path !== '/' && ! str_starts_with($path, '/me')) {
                    $ability = explode('/', $path)[1].':'.match ($method) {
                        'get' => 'read','post' => 'create','patch','put' => 'update','delete' => 'delete',
                    };
                    self::assertSame($ability, $operation['x-ability']);
                }
                self::assertArrayHasKey($method === 'post' ? 201 : 200, $operation['responses']);
                self::assertArrayHasKey(429, $operation['responses']);
            }
        }
        self::assertSame(array_unique($ids), $ids);
        self::assertEqualsCanonicalizing($expected, $actual);
        $refs = [];
        array_walk_recursive($doc, static function ($value, $key) use (&$refs): void {
            if ($key === '$ref') {
                $refs[$value] = true;
            }
        });
        foreach (array_keys($refs) as $ref) {
            self::assertStringStartsWith('#/components/', $ref);
            self::assertNotNull(data_get($doc, str_replace('/', '.', substr($ref, 2))));
        }
    }

    public function test_legacy_endpoint_stays_unavailable_with_old_configuration(): void
    {
        global $CONF;
        $CONF['xmlrpc_enabled'] = true;
        $this->get('/xmlrpc.php')->assertNotFound();
        $this->post('/xmlrpc.php')->assertNotFound();
    }
}
