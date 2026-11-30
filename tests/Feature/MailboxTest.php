<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\Login;
use App\Support\Pfa\Mailbox;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailboxTest extends TestCase
{
    private const OWNER = 'owner@allowed.test';

    private const OTHER = 'outside@outside.test';

    private const SECRET = "Fixture %'\\ password ";

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-mailbox-crud-');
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
            'database_tables' => ['mailbox' => 'managed_mailboxes'],
            'quota' => 'YES',
            'domain_quota' => 'YES',
            'quota_multiplier' => '1048576',
            'encrypt' => 'php_crypt:SHA512',
            'generate_password' => 'NO',
            'smtp_active_flag' => 'YES',
            'totp' => 'YES',
            'forgotten_user_password_reset' => 'YES',
            'mailbox_postcreation_script' => '',
            'mailbox_postedit_script' => '',
            'mailbox_postpassword_script' => '',
            'mailbox_postdeletion_script' => '',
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

        foreach (['allowed.test', 'outside.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual', 'maxquota' => 50, 'quota' => 100], throw_exceptions: true);
        }
        foreach ([self::OWNER, self::OTHER] as $mailbox) {
            [$local, $domain] = explode('@', $mailbox);
            db_insert('mailbox', [
                'username' => $mailbox, 'name' => $local, 'local_part' => $local, 'domain' => $domain,
                'password' => pacrypt('Original fixture password'), 'maildir' => "$domain/$local/",
            ], throw_exceptions: true);
            db_insert('alias', ['address' => $mailbox, 'domain' => $domain, 'goto' => $mailbox], throw_exceptions: true);
        }
        db_insert('admin', ['username' => 'scoped-admin', 'password' => 'unused'], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'allowed.test'], ['created'], true);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_mailbox_and_alias_writes_roll_back_together_and_keep_limits(): void
    {
        global $CONF;
        $username = 'new@allowed.test';
        $password = 'Synthetic fixture password123!';
        $input = ['password' => $password, 'password2' => $password, 'name' => 'New mailbox', 'quota' => 24, 'welcome_mail' => 0, 'x_backend' => 'fixture'];
        db_connect()->exec("ALTER TABLE test_managed_mailboxes ADD COLUMN x_backend VARCHAR(255) NOT NULL DEFAULT ''");
        $CONF['mailbox_struct_hook'] = static function (array $fields): array {
            $fields['x_backend'] = \PFAHandler::pacol(1, 1, 1, 'text', 'mailbox', '');

            return $fields;
        };
        $called = [];
        $CONF['mailbox_postcreation_hook'] = static function (string $name, array $values) use (&$called): void {
            $called = [$name, $values['quota'], $values['maildir'], $values['x_backend']];
        };
        app(PostfixAdmin::class)->labels('en');
        $create = new Mailbox(1, 'scoped-admin');
        self::assertFalse($create->init('new@outside.test'));
        self::assertTrue($create->init($username));
        self::assertFalse($create->set(['quota' => 51] + $input));
        self::assertArrayHasKey('quota', $create->errormsg);
        db_connect()->exec("CREATE TRIGGER reject_mailbox BEFORE INSERT ON test_managed_mailboxes BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertTrue($create->init($username));
        self::assertTrue($create->set($input), implode(' ', $create->errormsg));
        self::assertFalse($create->save());
        self::assertNull(db_query_one('SELECT address FROM test_alias WHERE address = ?', [$username]));
        self::assertSame([], $called);
        db_connect()->exec('DROP TRIGGER reject_mailbox');

        self::assertTrue($create->init($username));
        self::assertTrue($create->set($input), implode(' ', $create->errormsg));
        self::assertTrue($create->save(), implode(' ', $create->errormsg));
        self::assertSame($username, db_query_one('SELECT goto FROM test_alias WHERE address = ?', [$username])['goto']);
        $read = new Mailbox(0, 'scoped-admin');
        self::assertTrue($read->init($username));
        self::assertEquals(24, $read->result()['quota']);
        self::assertSame([$username, 24 * 1048576, $read->result()['maildir'], 'fixture'], $called);
        self::assertTrue((new Login('mailbox'))->login($username, $password));
        self::assertArrayNotHasKey('password', $read->result());

        db_connect()->exec("CREATE TRIGGER reject_mailbox_update BEFORE UPDATE ON test_managed_mailboxes BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertTrue($read->set(['active' => false]));
        self::assertFalse($read->save());
        self::assertContains(db_query_one('SELECT active FROM test_alias WHERE address = ?', [$username])['active'], [1, '1', true, 't']);
        db_connect()->exec('DROP TRIGGER reject_mailbox_update');
        self::assertTrue($read->init($username));
        self::assertTrue($read->set(['active' => false]));
        self::assertTrue($read->save());
        self::assertContains(db_query_one('SELECT active FROM test_alias WHERE address = ?', [$username])['active'], [0, '0', false, 'f']);

        db_insert('mailbox_app_password', ['username' => $username, 'description' => 'fixture', 'password_hash' => 'fixture'], [], true);
        db_insert('totp_exception_address', ['username' => $username, 'ip' => '192.0.2.40', 'description' => 'fixture'], throw_exceptions: true);
        self::assertTrue($read->init($username));
        self::assertTrue($read->delete(), implode(' ', $read->errormsg));
        self::assertNull(db_query_one('SELECT address FROM test_alias WHERE address = ?', [$username]));
        self::assertNull(db_query_one('SELECT id FROM test_mailbox_app_password WHERE username = ?', [$username]));
        self::assertNull(db_query_one('SELECT id FROM test_totp_exception_address WHERE username = ?', [$username]));
    }

    public function test_web_overview_forms_smtp_mfa_and_recovery_use_the_same_mailbox(): void
    {
        global $CONF;
        $username = self::OWNER;
        $auth = ['pfa.admin.username' => 'scoped-admin', 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'en'];
        $edit = '/edit.php?table=mailbox&edit='.rawurlencode($username);
        $this->withSession($auth);
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get('/list.php?table=mailbox')->assertOk()->assertSee($username)->assertDontSee(self::OTHER);
            $this->get('/list-virtual.php?domain=allowed.test&tab=mailbox')->assertOk()->assertSee($username);
            $this->get('/edit.php?table=mailbox&domain=allowed.test')->assertOk()->assertSee('value[local_part]', false);
            $this->get($edit)->assertOk()->assertSee('value[smtp_active]', false);
        }
        $this->post($edit, ['value' => ['smtp_active' => '0', 'name' => 'Renamed mailbox']])->assertRedirect();
        self::assertContains(db_query_one('SELECT smtp_active FROM test_managed_mailboxes WHERE username = ?', [$username])['smtp_active'], [0, '0', false, 'f']);

        db_update('mailbox', 'username', $username, ['totp_secret' => 'FIXTURE']);
        $this->get($edit)->assertOk()->assertSee('reset_totp')->assertDontSee('FIXTURE');
        $this->post($edit, ['reset_totp' => '1'])->assertRedirect($edit);
        self::assertNull(db_query_one('SELECT totp_secret FROM test_managed_mailboxes WHERE username = ?', [$username])['totp_secret']);

        $code = 'Synthetic mailbox recovery token';
        db_update('mailbox', 'username', $username, ['token' => pacrypt($code), 'token_validity' => date('Y-m-d H:i:s', time() + 600)]);
        $password = 'Recovered fixture password123!';
        $this->post('/users/password-change.php', [
            'fUsername' => $username, 'fCode' => $code, 'fPassword' => $password, 'fPassword2' => $password,
        ])->assertRedirect('/users/login.php');
        self::assertTrue((new Login('mailbox'))->login($username, $password));
        app(PostfixAdmin::class)->labels('en');
        self::assertFalse((new Mailbox)->recover($username, $code, '', $password, $password)['success']);
    }
}
