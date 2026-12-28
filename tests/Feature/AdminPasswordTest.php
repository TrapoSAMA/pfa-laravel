<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;
use App\Support\AdminPassword;
use App\Support\Pfa\Login;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminPasswordTest extends TestCase
{
    private const ADMIN = 'admin@allowed.test';

    private const OTHER = 'other@allowed.test';

    private const CURRENT = 'Old fixture password ';

    private const NEXT = ' New fixture password! ';

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-admin-password-');
        self::assertIsString($database);
        $this->database = $database;
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'postfixadmin.configured' => true]);
        $this->withoutVite();

        global $CONF;
        require_once base_path('pfa-config/config.inc.php');
        $CONF = array_replace($CONF, [
            'configured' => true,
            'database_type' => 'sqlite',
            'database_name' => $database,
            'database_prefix' => 'test_',
            'database_tables' => ['admin' => 'administrators'],
            'admin_struct_hook' => '',
            'encrypt' => 'php_crypt:SHA512',
            'password_validation' => ['/\\S{8}/' => 'password_too_short'],
            'emailcheck_resolve_domain' => false,
            'logging' => true,
            'language_hook' => '',
            'modern_ui' => false,
        ]);
        app(PostfixAdmin::class)->labels('en');
        ob_start();
        try {
            $upgraded = require base_path('scripts/pfa-schema.php');
        } finally {
            $output = ob_get_clean();
        }
        self::assertTrue($upgraded, (string) $output);

        foreach ([self::ADMIN, self::OTHER] as $username) {
            db_insert('admin', ['username' => $username, 'password' => pacrypt(self::CURRENT), 'active' => true], throw_exceptions: true);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_direct_change_checks_credentials_policy_and_exact_confirmation(): void
    {
        global $CONF;
        $CONF['api_revoke_on_password_change'] = true;
        app(PostfixAdmin::class)->labels('en');
        $apiKey = ApiAdmin::findOrFail(self::ADMIN)->createToken('change');
        $service = app(AdminPassword::class);
        $login = new Login('admin');
        self::assertArrayNotHasKey('password', $service->find(self::ADMIN) ?? []);
        self::assertArrayHasKey('oldpass', $service->change(self::ADMIN, '', self::NEXT, self::NEXT));
        self::assertArrayHasKey('password', $service->change(self::ADMIN, self::CURRENT, '', ''));
        self::assertArrayHasKey('password', $service->change(self::ADMIN, self::CURRENT, 'short', 'short'));
        self::assertArrayHasKey('password2', $service->change(self::ADMIN, self::CURRENT, self::NEXT, trim(self::NEXT)));
        self::assertArrayHasKey('username', $service->change('missing@allowed.test', self::CURRENT, self::NEXT, self::NEXT));
        self::assertSame([], db_query_all('SELECT action FROM test_log'));
        self::assertTrue($login->login(self::ADMIN, self::CURRENT));

        self::assertNotNull(AdminAccessToken::findToken($apiKey->plainTextToken));
        self::assertSame([], $service->change(self::ADMIN, self::CURRENT, self::NEXT, self::NEXT));
        self::assertNull(AdminAccessToken::findToken($apiKey->plainTextToken));
        self::assertTrue($login->login(self::ADMIN, self::NEXT));
        self::assertFalse($login->login(self::ADMIN, trim(self::NEXT)));
        self::assertTrue($login->login(self::OTHER, self::CURRENT));
        self::assertArrayHasKey('oldpass', $service->change(self::ADMIN, self::CURRENT, 'Different next password', 'Different next password'));
        $audit = db_query_all('SELECT username, domain, action, data FROM test_log');
        self::assertCount(1, $audit);
        self::assertStringStartsWith(self::ADMIN.' (', $audit[0]['username']);
        self::assertSame(['domain' => '', 'action' => 'edit_password', 'data' => self::ADMIN], array_diff_key($audit[0], ['username' => true]));

        db_update('admin', 'username', self::OTHER, ['active' => false]);
        self::assertNull($service->find(self::OTHER));
        self::assertArrayHasKey('username', $service->change(self::OTHER, self::CURRENT, self::NEXT, self::NEXT));
    }

    public function test_web_form_changes_only_the_signed_in_admin_in_both_modes(): void
    {
        global $CONF;
        $url = '/edit.php?table=adminpassword&edit='.rawurlencode(self::OTHER);
        $login = new Login('admin');
        $message = app(PostfixAdmin::class)->labels('en')['pPassword_password_current_text_error'];
        $current = self::CURRENT;
        $next = self::NEXT;

        foreach ([false, true] as $mode) {
            $CONF['modern_ui'] = $mode;
            $this->post('/login.php', ['fUsername' => self::ADMIN, 'fPassword' => $current, 'lang' => 'en'])->assertRedirect('/main.php');
            $this->get($url)->assertOk()->assertSee('value[oldpass]', false)->assertSee(self::ADMIN)->assertDontSee(self::OTHER);
            $this->post($url, ['value' => ['oldpass' => 'wrong', 'password' => $next, 'password2' => $next]])
                ->assertOk()->assertSee($message)->assertDontSee($next);
            $this->post($url, ['value' => ['username' => self::OTHER, 'oldpass' => $current, 'password' => $next, 'password2' => $next]])
                ->assertRedirect('/main.php')->assertSessionHas('pfa.admin_messages.success');
            self::assertTrue($login->login(self::ADMIN, $next));
            self::assertTrue($login->login(self::OTHER, self::CURRENT));
            $this->get($url)->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
            [$current, $next] = [$next, $current];
        }

        $this->post('/login.php', ['fUsername' => self::ADMIN, 'fPassword' => $current, 'lang' => 'en'])->assertRedirect('/main.php');
        $this->post($url, ['reset_totp' => '1'])->assertForbidden();
    }
}
