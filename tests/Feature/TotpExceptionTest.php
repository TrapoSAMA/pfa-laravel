<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\TotpException;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TotpExceptionTest extends TestCase
{
    private const OWNER = 'owner@allowed.test';

    private const OTHER = 'outside@outside.test';

    private const SECRET = "Fixture %'\\ password ";

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-totp-exception-');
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
            'database_tables' => ['totp_exception_address' => 'exception_rules'],
            'totp' => 'YES',
            'encrypt' => 'php_crypt:SHA512',
            'mailbox_post_totp_exception_add_script' => '',
            'mailbox_post_totp_exception_delete_script' => '',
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
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual'], throw_exceptions: true);
        }
        foreach ([self::OWNER, self::OTHER] as $mailbox) {
            [$local, $domain] = explode('@', $mailbox);
            db_insert('mailbox', [
                'username' => $mailbox, 'name' => $local, 'local_part' => $local, 'domain' => $domain,
                'password' => pacrypt('Fixture password'), 'maildir' => "$domain/$local/",
            ], throw_exceptions: true);
        }
        db_insert('admin', ['username' => 'scoped-admin', 'password' => pacrypt('Fixture password')], throw_exceptions: true);
        db_insert('admin', ['username' => 'global-admin', 'password' => pacrypt('Fixture password'), 'superadmin' => true], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'allowed.test'], ['created'], true);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_shared_operations_enforce_password_and_scope_before_writing(): void
    {
        $input = ['username' => 'allowed.test', 'password_current' => 'Fixture password', 'ip' => '192.0.2.11', 'description' => 'Managed domain'];
        $scoped = new TotpException(1, 'scoped-admin');
        self::assertTrue($scoped->init(''));
        self::assertFalse($scoped->set(['password_current' => 'wrong'] + $input));
        self::assertArrayHasKey('password_current', $scoped->errormsg);
        self::assertFalse($scoped->save());
        self::assertTrue($scoped->init(''));
        self::assertFalse($scoped->set(['username' => self::OTHER] + $input));
        self::assertArrayHasKey('username', $scoped->errormsg);
        self::assertTrue($scoped->init(''));
        self::assertFalse($scoped->set(['ip' => 'not-an-ip'] + $input));
        self::assertArrayHasKey('ip', $scoped->errormsg);
        self::assertTrue($scoped->replace($input));
        self::assertTrue($scoped->replace(['description' => 'Updated domain'] + $input));
        self::assertCount(1, db_query_all('SELECT id FROM test_exception_rules'));

        $global = new TotpException(1, 'global-admin');
        self::assertTrue($global->replace(['username' => '', 'ip' => '2001:db8::1', 'description' => 'Global fixture'] + $input));
        $globalRow = db_query_one('SELECT id, username FROM test_exception_rules WHERE ip = ?', ['2001:db8::1']);
        self::assertNull($globalRow['username']);

        $mailbox = new TotpException(1, self::OWNER, 0);
        self::assertTrue($mailbox->replace(['username' => self::OTHER, 'ip' => '192.0.2.12', 'description' => 'Mailbox fixture'] + $input));
        self::assertSame(self::OWNER, db_query_one('SELECT username FROM test_exception_rules WHERE ip = ?', ['192.0.2.12'])['username']);

        $read = new TotpException(0, self::OWNER, 0);
        self::assertTrue($read->getList([], [], 1, 0));
        self::assertCount(1, $read->result());
        self::assertTrue($read->init((string) $globalRow['id']));
        self::assertArrayNotHasKey('password_current', $read->result());
        self::assertSame(0, $read->result()['_can_edit']);
        self::assertFalse($read->delete());
        $admin = new TotpException(0, 'scoped-admin');
        self::assertFalse($admin->init((string) $globalRow['id']));
        $row = db_query_one('SELECT id FROM test_exception_rules WHERE ip = ?', ['192.0.2.11']);
        self::assertTrue($admin->init((string) $row['id']));
        self::assertFalse($admin->set(['description' => 'missing password']));
        self::assertArrayHasKey('password_current', $admin->errormsg);
        self::assertTrue($admin->init((string) $row['id']));
        self::assertTrue($admin->set(['description' => 'Partial edit', 'password_current' => 'Fixture password']));
        self::assertTrue($admin->save());
        self::assertTrue($admin->delete());
        self::assertNull(db_query_one('SELECT id FROM test_exception_rules WHERE id = ?', [$row['id']]));
    }

    public function test_hook_failure_reports_a_warning_after_the_change_is_committed(): void
    {
        global $CONF;
        $fail = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('exit(1);').' --';
        $CONF['mailbox_post_totp_exception_add_script'] = $fail;
        $CONF['mailbox_post_totp_exception_delete_script'] = $fail;
        app(PostfixAdmin::class)->labels('en');
        $create = new TotpException(1, self::OWNER, 0);
        $result = $create->replaceException([
            'password_current' => 'Fixture password', 'ip' => '192.0.2.18', 'description' => 'Hook fixture',
        ]);
        self::assertFalse($result['saved']);
        self::assertNotEmpty($result['errors']);
        $row = db_query_one('SELECT id FROM test_exception_rules WHERE ip = ?', ['192.0.2.18']);
        $remove = new TotpException(0, self::OWNER, 0);
        self::assertNotNull($remove->find((string) $row['id']));
        $result = $remove->remove((string) $row['id'], dedicated: true);
        self::assertFalse($result['saved']);
        self::assertNotEmpty($result['errors']);
        self::assertNull(db_query_one('SELECT id FROM test_exception_rules WHERE id = ?', [$row['id']]));
    }

    public function test_web_preserves_both_forms_and_revokes_only_authorized_rows(): void
    {
        global $CONF;
        $this->withSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => self::OWNER, 'pfa.language' => 'en']);
        $url = '/totp-exceptions.php';
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($url)->assertOk()->assertSee('fPassword_current')->assertSee('fUser');
            $this->get('/users'.$url)->assertOk()->assertSee('fPassword_current')->assertDontSee('name="fUser"', false);
            $this->get('/list.php?table=totpexception')->assertOk();
        }
        $input = ['action' => 'add', 'fUser' => self::OTHER, 'fPassword_current' => 'Fixture password', 'fIp' => '192.0.2.20', 'fDesc' => 'Direct web fixture'];
        $this->post($url, $input)->assertForbidden();
        $this->post($url, ['fUser' => 'allowed.test', 'fPassword_current' => 'wrong'] + $input)->assertOk();
        self::assertSame([], db_query_all('SELECT id FROM test_exception_rules'));
        $this->post($url, ['fUser' => 'allowed.test'] + $input)->assertRedirect($url);
        $row = db_query_one('SELECT id FROM test_exception_rules WHERE ip = ?', ['192.0.2.20']);
        $this->get('/edit.php?table=totpexception&edit='.$row['id'])->assertOk()->assertSee('value[password_current]', false);
        $this->post('/users'.$url, ['action' => 'revoke', 'fId' => $row['id']])->assertForbidden();
        $this->post($url, ['action' => 'revoke', 'fId' => $row['id']])->assertRedirect($url);
        self::assertSame([], db_query_all('SELECT id FROM test_exception_rules'));
    }
}
