<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;
use App\Support\Pfa\Admin;
use App\Support\Pfa\Login;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminTest extends TestCase
{
    private const ADMIN = 'admin@allowed.test';

    private const OTHER = 'other@allowed.test';

    private const CURRENT = 'Old fixture password ';

    private const NEXT = ' New fixture password! ';

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-admin-');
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
            'forgotten_admin_password_reset' => 'YES',
            'totp' => 'NO',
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

        foreach (['allowed.test', 'other.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual'], throw_exceptions: true);
        }
        foreach ([self::ADMIN, self::OTHER] as $username) {
            db_insert('admin', ['username' => $username, 'password' => pacrypt(self::CURRENT), 'active' => true, 'superadmin' => $username === self::ADMIN], throw_exceptions: true);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_legacy_assignment_neither_grants_access_nor_survives_upgrade(): void
    {
        db_insert('domain', ['domain' => 'ALL', 'description' => '', 'transport' => ''], throw_exceptions: true);
        foreach (['ALL', 'allowed.test'] as $domain) {
            db_insert('domain_admins', ['username' => self::OTHER, 'domain' => $domain], ['created'], true);
        }
        self::assertFalse(check_owner(self::OTHER, 'other.test'));
        self::assertFalse(check_owner(self::ADMIN, 'ALL'));
        self::assertSame(['allowed.test'], list_domains_for_admin(self::OTHER));
        db_connect()->exec("UPDATE test_config SET value = '1862' WHERE name = 'version'");
        ob_start();
        try {
            self::assertTrue(_do_upgrade(1862));
        } finally {
            ob_end_clean();
        }
        self::assertSame([], db_query_all("SELECT domain FROM test_domain WHERE domain = 'ALL'"));
        self::assertSame(['allowed.test'], array_column(db_query_all('SELECT domain FROM test_domain_admins'), 'domain'));
        self::assertSame(['allowed.test', 'other.test'], list_domains_for_admin(self::ADMIN));
        self::assertSame(['allowed.test'], list_domains_for_admin(self::OTHER));
    }

    public function test_failed_cleanup_rolls_back_assignments(): void
    {
        db_insert('domain', ['domain' => 'ALL', 'description' => '', 'transport' => ''], throw_exceptions: true);
        db_insert('domain_admins', ['username' => self::ADMIN, 'domain' => 'ALL'], ['created'], true);
        db_connect()->exec("CREATE TRIGGER reject_cleanup BEFORE DELETE ON test_domain BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        try {
            upgrade_1863();
            self::fail('Expected cleanup to fail.');
        } catch (\PDOException $error) {
            self::assertStringContainsString('fixture', $error->getMessage());
        }
        self::assertSame(['ALL'], array_column(db_query_all('SELECT domain FROM test_domain_admins'), 'domain'));
    }

    public function test_setup_renders_before_and_after_configuration(): void
    {
        global $CONF;
        $CONF['configured'] = false;
        $CONF['setup_password'] = 'changeme';

        $this->get('/setup.php')
            ->assertOk()
            ->assertSee('Generate setup_password')
            ->assertDontSee('pfa-delete-confirmation');

        $CONF['configured'] = true;
        $CONF['setup_password'] = password_hash(self::CURRENT, PASSWORD_DEFAULT);

        $this->get('/setup.php')
            ->assertOk()
            ->assertSee('Add a global administrator')
            ->assertDontSee('pfa-delete-confirmation');
    }

    public function test_crud_preserves_authorization_and_updates_assignments_atomically(): void
    {
        $target = 'new@allowed.test';
        $values = ['password' => self::NEXT, 'password2' => self::NEXT, 'domains' => ['allowed.test'], 'superadmin' => '1'];
        $denied = new Admin(1, self::OTHER);
        self::assertFalse($denied->create($target, $values)['saved']);
        self::assertSame([], (new Admin(0, self::OTHER))->search());

        $admin = new Admin(1, self::ADMIN);
        $invalid = $admin->create($target, ['domains' => ['ALL']] + $values);
        self::assertFalse($invalid['saved']);
        self::assertArrayHasKey('domains', $invalid['errors']);
        $invalid = $admin->create($target, ['password2' => trim(self::NEXT)] + $values);
        self::assertFalse($invalid['saved']);
        self::assertArrayHasKey('password2', $invalid['errors']);

        db_connect()->exec("CREATE TRIGGER reject_assignment BEFORE INSERT ON test_domain_admins WHEN NEW.domain = 'allowed.test' BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertFalse($admin->create($target, $values)['saved']);
        self::assertSame([], db_query_all("SELECT username FROM test_administrators WHERE username = '$target'"));
        self::assertSame([], db_query_all("SELECT domain FROM test_domain_admins WHERE username = '$target'"));
        self::assertSame([], db_query_all('SELECT action FROM test_log'));
        db_connect()->exec('DROP TRIGGER reject_assignment');

        self::assertTrue($admin->create($target, $values)['saved']);
        self::assertTrue((new Login('admin'))->login($target, self::NEXT));
        self::assertSame(['allowed.test'], array_column(db_query_all("SELECT domain FROM test_domain_admins WHERE username = '$target' ORDER BY domain"), 'domain'));

        self::assertTrue(check_owner($target, 'other.test'));
        self::assertFalse(check_owner($target, 'missing.test'));
        self::assertSame([], db_query_all("SELECT domain FROM test_domain WHERE domain = 'ALL'"));

        $edit = new Admin(0, self::ADMIN);
        $row = $edit->find($target);
        foreach (['password', 'password2', 'token', 'totp_secret'] as $secret) {
            self::assertArrayNotHasKey($secret, $row);
        }
        self::assertSame(['allowed.test'], $row['domains']);
        self::assertTrue($edit->update($target, ['domains' => 'other.test', 'superadmin' => 0, 'password' => '', 'password2' => ''])['saved']);
        self::assertSame(['other.test'], array_column(db_query_all("SELECT domain FROM test_domain_admins WHERE username = '$target'"), 'domain'));
        self::assertTrue((new Login('admin'))->login($target, self::NEXT));
        self::assertArrayHasKey($target, $edit->search(['active' => 1], [], 1, 1));
        $issued = ApiAdmin::findOrFail($target)->createToken('delete-test');
        self::assertTrue($edit->remove($target)['saved']);
        self::assertNull($issued->accessToken->fresh());
        self::assertSame([], db_query_all("SELECT domain FROM test_domain_admins WHERE username = '$target'"));
        self::assertSame(['create_admin', 'edit_admin', 'delete_admin'], array_column(db_query_all("SELECT action FROM test_log WHERE data = '$target' ORDER BY rowid"), 'action'));
    }

    public function test_web_forms_and_recovery_preserve_the_existing_account_flows(): void
    {
        global $CONF;
        $list = '/list.php?table=admin';
        $edit = '/edit.php?table=admin&edit='.rawurlencode(self::OTHER);
        $this->withPortalSession(['pfa.admin.username' => self::OTHER, 'pfa.language' => 'en']);
        $this->get($edit)->assertForbidden();
        $this->get($list)->assertForbidden();

        $this->withPortalSession(['pfa.admin.username' => self::ADMIN, 'pfa.language' => 'en']);
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($list)->assertOk()->assertSee(self::OTHER);
            $this->get('/edit.php?table=admin')->assertOk()->assertSee('value[username]', false);
            $this->get($edit)->assertOk()->assertSee('value[password2]', false);
        }
        $this->post($edit, ['value' => ['active' => '1', 'domains' => ['other.test'], 'password' => '', 'password2' => '']])->assertRedirect($list);
        $this->post('/editactive.php', ['table' => 'admin', 'id' => self::OTHER, 'active' => '0'])->assertRedirect($list);
        self::assertFalse((new Login('admin'))->login(self::OTHER, self::CURRENT));
        $this->post('/editactive.php', ['table' => 'admin', 'id' => self::OTHER, 'active' => '1'])->assertRedirect($list);

        $apiKey = ApiAdmin::findOrFail(self::OTHER)->createToken('recovery');
        $code = 'Synthetic recovery token';
        db_update('admin', 'username', self::OTHER, ['token' => pacrypt($code), 'token_validity' => date('Y-m-d H:i:s', time() + 600)]);
        $recovery = ['fUsername' => self::OTHER, 'fCode' => $code];
        $this->post('/password-change.php', $recovery + ['fPassword' => 'short', 'fPassword2' => 'short'])->assertOk();
        self::assertTrue((new Login('admin'))->login(self::OTHER, self::CURRENT));
        self::assertNotNull(AdminAccessToken::findToken($apiKey->plainTextToken));
        $this->post('/password-change.php', $recovery + ['fPassword' => self::NEXT, 'fPassword2' => self::NEXT])->assertRedirect('/login.php');
        self::assertNull(AdminAccessToken::findToken($apiKey->plainTextToken));
        self::assertTrue((new Login('admin'))->login(self::OTHER, self::NEXT));
        self::assertFalse((new Admin)->recover(self::OTHER, $code, '', self::CURRENT, self::CURRENT)['success']);

        $this->withPortalSession(['pfa.admin.username' => self::ADMIN, 'pfa.language' => 'en']);
        $CONF['totp'] = 'YES';
        db_update('admin', 'username', self::OTHER, ['totp_secret' => 'TESTFIXTURE']);
        $this->get($edit)->assertOk()->assertSee('reset_totp')->assertDontSee('TESTFIXTURE');
        $this->post($edit, ['reset_totp' => '1'])->assertRedirect($edit);
        self::assertNull(db_query_one('SELECT totp_secret FROM test_administrators WHERE username = :username', ['username' => self::OTHER])['totp_secret']);
        $this->post('/delete.php', ['table' => 'admin', 'delete' => self::OTHER])->assertRedirect($list);
    }

    public function test_setup_operator_can_create_a_superadministrator(): void
    {
        $username = 'setup-admin@allowed.test';
        $admin = new Admin(1, 'setup.php');
        self::assertFalse($admin->create($username, [])['saved']);
        define('POSTFIXADMIN_SETUP', 1);
        self::assertTrue($admin->create($username, ['password' => self::NEXT, 'password2' => self::NEXT, 'superadmin' => 1])['saved']);
        self::assertTrue((new Login('admin'))->login($username, self::NEXT));
        self::assertSame([], array_column(db_query_all('SELECT domain FROM test_domain_admins WHERE username = :username', compact('username')), 'domain'));
    }
}
