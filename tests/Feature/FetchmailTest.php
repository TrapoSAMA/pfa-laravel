<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\AccountField;
use App\Support\Pfa\Fetchmail;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FetchmailTest extends TestCase
{
    private const OWNER = 'owner@allowed.test';

    private const OTHER = 'outside@outside.test';

    private const SECRET = "Fixture %'\\ password ";

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-fetchmail-');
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
            'database_tables' => ['fetchmail' => 'fetch_rules'],
            'fetchmail' => 'YES',
            'fetchmail_extra_options' => 'NO',
            'fetchmail_allowed_endpoints' => 'pop.example.test:995',
            'fetchmail_struct_hook' => '',
            'emailcheck_resolve_domain' => false,
            'logging' => true,
            'language_hook' => '',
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
                'password' => 'unused', 'maildir' => "$domain/$local/",
            ], throw_exceptions: true);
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

    public function test_installed_cli_delegates_and_returns_the_runner_status(): void
    {
        $script = base_path('scripts/fetchmail.php');
        foreach (['--help' => 0, '--invalid' => 1] as $option => $expected) {
            $process = new \Symfony\Component\Process\Process([PHP_BINARY, $script, $option], sys_get_temp_dir());
            self::assertSame($expected, $process->run());
            self::assertStringContainsString($expected ? 'Invalid arguments' : 'Usage:', $process->getOutput().$process->getErrorOutput());
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertTrue(is_executable($script));
        }
    }

    public function test_cli_diagnostics_repair_private_directory_and_test_without_polling(): void
    {
        $dir = $this->database.'.cli';
        mkdir($dir, 0700);
        $ini = $dir.'/test.ini';
        $binary = $dir.'/probe';
        $run = $dir.'/fetchmail';
        try {
            file_put_contents($binary, "#!/bin/sh\ntest \"\$1\" = --check || exit 5\nexit 1\n");
            chmod($binary, 0700);
            file_put_contents($ini, "db_type = SQLite\ndb_name = $this->database\ndb_table = test_fetch_rules\n"
                ."fetchmail_binary = $binary\nrun_dir = $run\nallowed_endpoints = pop.example.test:995\n");
            $execute = static function (string ...$options) use ($ini): int {
                $process = new \Symfony\Component\Process\Process([PHP_BINARY, base_path('scripts/fetchmail.php'), '--config', $ini, ...$options], sys_get_temp_dir());

                return $process->run();
            };
            self::assertSame(0, $execute('--check'));
            chmod($run, 0755);
            self::assertSame(0, $execute('--fix'));
            clearstatcache(true, $run);
            self::assertSame(0700, fileperms($run) & 0777);
            self::assertTrue((new Fetchmail(1, 'scoped-admin'))->create('', ['active' => '0'] + $this->formValues())['saved']);
            $before = db_query_one('SELECT * FROM test_fetch_rules');
            self::assertSame(0, $execute('--test', (string) $before['id']));
            self::assertSame(1, $execute('--test', '0'));
            self::assertSame(1, $execute('--test', '999999'));
            self::assertSame($before, db_query_one('SELECT * FROM test_fetch_rules'));
            file_put_contents($binary, "#!/bin/sh\ntest \"\$1\" = -f || exit 5\necho success\n");
            file_put_contents($ini, "require_validation = YES\n", FILE_APPEND);
            db_query("UPDATE test_fetch_rules SET active = 1, date = '2000-01-01', validation_state = 'pending:fixture'");
            self::assertSame(0, $execute());
            self::assertSame('2000-01-01', db_query_one('SELECT date FROM test_fetch_rules')['date']);
            db_query("UPDATE test_fetch_rules SET validation_state = 'ok:fixture'");
            self::assertSame(0, $execute());
            self::assertSame('success', trim(db_query_one('SELECT returned_text FROM test_fetch_rules')['returned_text']));
        } finally {
            @unlink($binary);
            @unlink($ini);
            @unlink($run.'/fetchmail-php.lock');
            @rmdir($run);
            @rmdir($dir);
        }
    }

    public function testFetchmailCreatesPrivateRuntimeDirectoryAndPreservesExistingPermissions(): void
    {
        $dir = sys_get_temp_dir() . '/pfa-run-' . bin2hex(random_bytes(12));
        try {
            \App\Support\Pfa\FetchmailRunner::ensureRunDirectory($dir);
            self::assertSame(0700, fileperms($dir) & 0777);
            chmod($dir, 0750);
            \App\Support\Pfa\FetchmailRunner::ensureRunDirectory($dir);
            clearstatcache(true, $dir);
            self::assertSame(0750, fileperms($dir) & 0777);
            $this->expectException(\RuntimeException::class);
            \App\Support\Pfa\FetchmailRunner::ensureRunDirectory('relative/path');
        } finally {
            rmdir($dir);
        }
    }

    public function test_direct_operations_keep_credentials_compatible_and_enforce_mailbox_scope(): void
    {
        $new = new Fetchmail(1, 'scoped-admin');
        $values = $this->formValues();
        foreach ([
            'mailbox' => self::OTHER, 'src_server' => 'not a hostname', 'src_user' => '',
            'src_password' => '', 'poll_time' => '0', 'protocol' => 'unsupported', 'src_auth' => 'unsupported',
        ] as $field => $bad) {
            $result = $new->create('', [$field => $bad] + $values);
            self::assertFalse($result['saved']);
            self::assertArrayHasKey($field, $result['errors']);
        }
        self::assertSame([], db_query_all('SELECT id FROM test_fetch_rules'));

        self::assertTrue($new->create('', $values + ['domain' => 'outside.test', 'mda' => 'ignored'])['saved']);
        $row = db_query_one('SELECT * FROM test_fetch_rules');
        $id = (string) $row['id'];
        self::assertSame('allowed.test', $row['domain']);
        self::assertSame(self::SECRET, base64_decode($row['src_password'], true));
        self::assertSame('', $row['mda']);

        $job = new Fetchmail(0, 'scoped-admin');
        self::assertArrayNotHasKey('src_password', $job->find($id));
        self::assertTrue($job->update($id, ['src_folder' => 'INBOX'])['saved']);
        self::assertTrue($job->update($id, ['src_password' => '', 'poll_time' => '12'])['saved']);
        self::assertSame($row['src_password'], db_query_one('SELECT src_password FROM test_fetch_rules')['src_password']);

        self::assertTrue($job->update($id, ['src_password' => 'new fixture secret'])['saved']);
        self::assertSame(base64_encode('new fixture secret'), db_query_one('SELECT src_password FROM test_fetch_rules')['src_password']);
        self::assertTrue($job->remove($id)['saved']);
        self::assertSame([], db_query_all('SELECT id FROM test_fetch_rules'));
        $audit = db_query_all('SELECT action, data FROM test_log');
        self::assertCount(5, $audit);
        self::assertContains(['action' => 'create_fetchmail', 'data' => ''], $audit);
        self::assertContains(['action' => 'delete_fetchmail', 'data' => $id], $audit);
        self::assertStringNotContainsString('fixture secret', (string) json_encode($audit));
    }

    public function test_explicit_operations_keep_credentials_write_only_and_preserve_empty_updates(): void
    {
        $create = new Fetchmail(1, 'scoped-admin');
        self::assertFalse($create->create('', ['mailbox' => self::OTHER] + $this->formValues())['saved']);
        self::assertTrue($create->create('', $this->formValues())['saved']);
        $stored = db_query_one('SELECT id, src_password FROM test_fetch_rules');
        $id = (string) $stored['id'];
        $edit = new Fetchmail(0, 'scoped-admin');
        self::assertArrayNotHasKey('src_password', $edit->find($id));
        self::assertArrayNotHasKey('src_password', $edit->search()[(int) $id]);
        self::assertTrue($edit->update($id, ['src_password' => '', 'src_folder' => 'INBOX'])['saved']);
        self::assertSame($stored['src_password'], db_query_one('SELECT src_password FROM test_fetch_rules')['src_password']);
        self::assertTrue($edit->remove($id)['saved']);
        self::assertNull($edit->find($id));
    }

    public function test_shared_web_form_and_csv_preserve_settings_custom_fields_and_access(): void
    {
        global $CONF;
        db_connect()->exec("ALTER TABLE test_fetch_rules ADD COLUMN x_note VARCHAR(255) NOT NULL DEFAULT ''");
        $CONF['fetchmail_struct_hook'] = static function (array $fields): array {
            $fields['x_note'] = AccountField::define(1, 1, 1, 'text', '', '', 'hook default');
            $fields['x_note']['label'] = 'Job note';

            return $fields;
        };
        $outside = new Fetchmail(1);
        self::assertTrue($outside->create('', ['mailbox' => self::OTHER, 'src_user' => 'Outside source'] + $this->formValues())['saved']);

        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en', 'pfa.virtual.domain' => 'allowed.test']);
        $form = '/edit.php?table=fetchmail';
        $list = '/list.php?table=fetchmail';
        $this->get($form.'&mailbox='.rawurlencode(self::OWNER))->assertOk()->assertSee('Job note')
            ->assertSee('value="'.self::OWNER.'" selected', false)->assertDontSee(self::OTHER)
            ->assertDontSee('value[mda]', false)
            ->assertSeeInOrder(['data-fetchmail-connection', 'value[protocol]', 'value[usessl]', 'value[src_port]', '</fieldset>', 'value[src_user]'], false);
        $this->post($form, ['value' => ['src_user' => 'remote@example.test', 'x_note' => 'Scoped job', 'mda' => 'ignored'] + $this->formValues()])
            ->assertRedirect($list);
        $row = db_query_one("SELECT * FROM test_fetch_rules WHERE domain='allowed.test'");
        self::assertSame('Scoped job', $row['x_note']);
        self::assertSame('', $row['mda']);

        $attemptOutput = "First line\n<fixture>";
        db_connect()->prepare("UPDATE test_fetch_rules SET returned_text = ? WHERE domain = 'allowed.test'")->execute([$attemptOutput]);
        $this->get($list.'&search[x_note]=Scoped&searchmode[x_note]=CONT')->assertOk()
            ->assertSeeInOrder(['Remote account', 'Status', 'Last attempt', 'Actions', '<div class="text-break">remote@example.test</div>', '<span class="text-break">pop.example.test</span>', 'aria-controls="fetchmail-detail-0"', 'View details', 'ti-trash', 'id="fetchmail-detail-0"', 'colspan="5"', 'Scoped job'], false)
            ->assertSee('js/delete-confirmation.js')
            ->assertSee('data-delete-confirm="Do you really want to delete the fetchmail job '.self::OWNER."?\nRemote account: remote@example.test\nServer: pop.example.test\"", false)
            ->assertSee('name="delete" value="'.$row['id'].'"', false)
            ->assertDontSee('<details class="d-inline-block">', false)
            ->assertSee($attemptOutput)->assertDontSee($attemptOutput, false)
            ->assertDontSee('aria-label="Disable"', false)->assertDontSee('aria-label="Enable"', false)
            ->assertDontSee('Outside source')->assertDontSee($row['src_password']);
        $csv = $this->get($list.'&output=csv')->assertOk()->streamedContent();
        self::assertStringContainsString('Scoped job', $csv);
        self::assertStringNotContainsString('Outside source', $csv);
        self::assertStringNotContainsString($row['src_password'], $csv);

        $id = (string) $row['id'];
        $this->get($form.'&edit='.$id)->assertOk()->assertDontSee($row['src_password'])
            ->assertSee('name="value[src_port]"', false)->assertSee('value="995"', false);
        $this->post($form.'&edit='.$id, ['value' => ['src_password' => '', 'src_folder' => 'INBOX']])->assertRedirect($list);
        $this->post('/editactive.php', ['table' => 'fetchmail', 'id' => $id, 'active' => '0'])->assertRedirect();
        $edited = db_query_one('SELECT src_password, src_folder, active FROM test_fetch_rules WHERE id = ?', [$id]);
        self::assertSame($row['src_password'], $edited['src_password']);
        self::assertSame('INBOX', $edited['src_folder']);
        self::assertSame(0, (int) $edited['active']);

        $outsideId = (string) db_query_one("SELECT id FROM test_fetch_rules WHERE domain='outside.test'")['id'];
        $this->get($form.'&edit='.$outsideId)->assertRedirect($list);
        $this->post('/delete.php', ['table' => 'fetchmail', 'delete' => $outsideId])->assertRedirect($list);
        self::assertNotNull(db_query_one('SELECT id FROM test_fetch_rules WHERE id = ?', [$outsideId]));

        $CONF['fetchmail_extra_options'] = 'YES';
        $this->get($form.'&edit='.$id)->assertOk()->assertSee('value[extra_options]', false);
        $this->post('/delete.php', ['table' => 'fetchmail', 'delete' => $id])->assertRedirect($list);
        self::assertNull(db_query_one('SELECT id FROM test_fetch_rules WHERE id = ?', [$id]));
    }

    public function test_connection_validation_requires_authorized_rule_and_invalidates_connection_changes(): void
    {
        global $CONF;
        $binary = $this->database.'.fetchmail';
        $attempts = $binary.'.attempts';
        $this->beforeApplicationDestroyed(static function () use ($binary, $attempts): void {
            unlink($binary);
            unlink($attempts);
        });
        file_put_contents($attempts, '');
        file_put_contents($binary, "#!/bin/sh\nprintf x >>".escapeshellarg($attempts)."\ntest \"\$1\" = --check || exit 5\nexit 1\n");
        chmod($binary, 0700);
        $CONF['fetchmail_validation_enabled'] = 'YES';
        $CONF['fetchmail_binary'] = $binary;
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $form = '/edit.php?table=fetchmail';
        $list = '/list.php?table=fetchmail';
        $this->post($form, ['value' => $this->formValues()])->assertRedirect($list);
        $rule = db_query_one("SELECT id, date, active, validation_state FROM test_fetch_rules WHERE domain = 'allowed.test'");
        $id = (string) $rule['id'];
        self::assertSame(0, (int) $rule['active']);
        self::assertStringStartsWith('pending:', $rule['validation_state']);
        $this->get($list)->assertOk()->assertSee('Validate connection')->assertSee('Pending validation')
            ->assertDontSee('aria-label="Enable"', false)->assertDontSee('aria-label="Disable"', false);
        app(PostfixAdmin::class)->labels('en');

        $outside = new Fetchmail(1);
        self::assertTrue($outside->create('', ['mailbox' => self::OTHER] + $this->formValues())['saved']);
        $outsideId = (string) db_query_one("SELECT id FROM test_fetch_rules WHERE domain = 'outside.test'")['id'];
        $this->post('/validate-fetchmail.php', ['id' => $outsideId])->assertForbidden();
        self::assertSame('', file_get_contents($attempts));

        $status = ['table' => 'fetchmail', 'id' => $id, 'active' => '1'];
        $this->post('/editactive.php', $status)->assertRedirect();
        self::assertSame(0, (int) db_query_one('SELECT active FROM test_fetch_rules WHERE id = ?', [$id])['active']);
        $this->post('/validate-fetchmail.php', ['id' => $id])->assertRedirect($list);
        self::assertSame('x', file_get_contents($attempts));
        $checked = db_query_one('SELECT date, active, validation_state FROM test_fetch_rules WHERE id = ?', [$id]);
        self::assertStringStartsWith('ok:', $checked['validation_state']);
        self::assertSame($rule['date'], $checked['date']);
        self::assertSame(1, (int) $checked['active']);
        $this->get($list)->assertOk()->assertSee('aria-label="Disable"', false);
        $this->post('/editactive.php', ['active' => '0'] + $status)->assertRedirect();
        self::assertSame(0, (int) db_query_one('SELECT active FROM test_fetch_rules WHERE id = ?', [$id])['active']);
        $this->get($list)->assertOk()->assertSee('aria-label="Enable"', false);
        $this->post('/editactive.php', $status)->assertRedirect();
        self::assertSame(1, (int) db_query_one('SELECT active FROM test_fetch_rules WHERE id = ?', [$id])['active']);
        file_put_contents($binary, "#!/bin/sh\necho Application-specific password required >&2\nexit 3\n");
        $this->post('/validate-fetchmail.php', ['id' => $id])->assertRedirect($list);
        $failed = db_query_one('SELECT active, validation_state FROM test_fetch_rules WHERE id = ?', [$id]);
        self::assertStringStartsWith('app_password:', $failed['validation_state']);
        self::assertSame(0, (int) $failed['active']);
        $this->get($list)->assertOk()->assertSee('Configured password is not supported')->assertSee('The server requires an app password')
            ->assertSee('Connection check')->assertSee('Fetchmail exit code: 3');
        $this->post($form.'&edit='.$id, ['value' => ['src_user' => 'changed', 'src_password' => '']])->assertRedirect($list);
        $edited = db_query_one('SELECT active, validation_state, src_password FROM test_fetch_rules WHERE id = ?', [$id]);
        self::assertStringStartsWith('pending:', $edited['validation_state']);
        self::assertSame(0, (int) $edited['active']);
        self::assertSame(self::SECRET, base64_decode($edited['src_password'], true));
    }

    public function test_fetchmail_enforces_destination_policy_and_encrypts_credentials(): void
    {
        global $CONF;
        $keyFile = tempnam(sys_get_temp_dir(), 'pfa-fetchmail-key-');
        self::assertIsString($keyFile);
        try {
            file_put_contents($keyFile, random_bytes(32));
            $CONF['fetchmail_password_key_file'] = $keyFile;
            \App\Support\Pfa\Config::write('fetchmail_password_key_file', $keyFile);
            $job = new Fetchmail(1);
            self::assertTrue($job->create('', $this->formValues())['saved']);
            $row = db_query_one('SELECT * FROM test_fetch_rules');
            self::assertStringStartsWith('enc:v1:', $row['src_password']);
            self::assertSame(self::SECRET, \App\Support\Pfa\FetchmailOAuth::decodePassword($row['src_password'], $keyFile));
            self::assertSame(self::SECRET, \App\Support\Pfa\FetchmailOAuth::decodePassword(base64_encode(self::SECRET), $keyFile));
            self::assertTrue(\App\Support\Pfa\FetchmailTransport::destinationAllowed($row, 'pop.example.test:995'));
            self::assertFalse(\App\Support\Pfa\FetchmailTransport::destinationAllowed($row, 'pop.example.test:110'));
            self::assertSame('unsupported', \App\Support\Pfa\FetchmailTransport::checkConnection($row, '/unused', '', $keyFile));
        } finally {
            unlink($keyFile);
        }
    }

    public function test_mailbox_portal_is_opt_in_and_scopes_every_operation_to_the_signed_in_owner(): void
    {
        global $CONF;
        $this->withPortalSession(['pfa.mailbox.username' => self::OWNER, 'pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $list = '/users/list.php?table=fetchmail';
        $form = '/users/edit.php?table=fetchmail';
        $this->get($list)->assertForbidden();
        $this->get($form)->assertForbidden();
        foreach (['user_fetchmail' => 'YES', 'fetchmail_validation_enabled' => 'YES'] as $name => $value) {
            $CONF[$name] = $value;
            \App\Support\Pfa\Config::write($name, $value);
        }
        $this->get($form)->assertOk()->assertDontSee('name="value[mailbox]"', false)
            ->assertSee('js/fetchmail.js', false)->assertSee('/users/list.php?table=fetchmail', false);
        $this->post($form, ['value' => ['mailbox' => self::OTHER] + $this->formValues()])->assertRedirect($list);
        $row = db_query_one('SELECT * FROM test_fetch_rules');
        self::assertSame(self::OWNER, $row['mailbox']);
        self::assertSame('allowed.test', $row['domain']);
        $id = (string) $row['id'];
        $this->get($list)->assertOk()->assertSee('/users/validate-fetchmail.php', false)->assertSee('fixture user')
            ->assertSee('data-delete-confirm="Do you really want to delete the fetchmail job '.self::OWNER."?\nRemote account: fixture user\nServer: pop.example.test\"", false)
            ->assertSee('name="delete" value="'.$id.'"', false);
        $this->get('/users/list.php?table=domain')->assertForbidden();
        $this->post('/users/editactive.php', ['table' => 'fetchmail', 'id' => $id, 'active' => '1'])->assertRedirect($list);
        self::assertSame(0, (int) db_query_one('SELECT active FROM test_fetch_rules')['active']);
        db_insert('mailbox', ['username' => 'peer@allowed.test', 'domain' => 'allowed.test', 'local_part' => 'peer', 'name' => 'Peer',
            'maildir' => 'allowed.test/peer/', 'password' => 'unused'], throw_exceptions: true);
        foreach (['peer@allowed.test', self::OTHER] as $mailbox) {
            self::assertTrue((new Fetchmail(1, $mailbox, 0))->create('', ['src_user' => $mailbox] + $this->formValues())['saved']);
        }
        $peer = (string) db_query_one("SELECT id FROM test_fetch_rules WHERE mailbox = 'peer@allowed.test'")['id'];
        $this->get($list.'&username=scoped-admin')->assertDontSee('peer@allowed.test')->assertDontSee(self::OTHER);
        self::assertStringNotContainsString('peer@allowed.test', $this->get($list.'&output=csv')->streamedContent());
        $this->post('/users/validate-fetchmail.php', ['id' => $peer])->assertForbidden();
        $this->post($form.'&edit='.$peer, ['value' => ['src_user' => 'changed']])->assertRedirect($list);
        $this->post('/users/delete.php', ['table' => 'fetchmail', 'delete' => $peer])->assertRedirect($list);
        self::assertSame('peer@allowed.test', db_query_one('SELECT src_user FROM test_fetch_rules WHERE id = ?', [$peer])['src_user']);
        $this->get('/list.php?table=fetchmail')->assertOk()->assertSee('peer@allowed.test')->assertSee('fixture user')->assertDontSee(self::OTHER);
        db_insert('admin', ['username' => 'global-admin', 'password' => 'unused', 'superadmin' => 1], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'global-admin', 'domain' => 'ALL'], ['created'], true);
        $this->withPortalSession(['pfa.admin.username' => 'global-admin', 'pfa.mailbox.username' => self::OWNER, 'pfa.language' => 'en']);
        $this->get('/list.php?table=fetchmail')->assertOk()->assertSee('peer@allowed.test')->assertSee('fixture user')->assertSee(self::OTHER);
        $this->post('/users/delete.php', ['table' => 'fetchmail', 'delete' => $id])->assertRedirect($list);
        self::assertNull(db_query_one('SELECT id FROM test_fetch_rules WHERE id = ?', [$id]));
    }

    public function test_oauth_web_checks_getmail_before_redirect_and_rejects_replay(): void
    {
        global $CONF;
        $file = $this->database.'.json';
        $binary = $this->database.'.getmail';
        $key = $this->database.'.key';
        $this->beforeApplicationDestroyed(static function () use ($file, $binary, $key): void {
            @unlink($file);
            @unlink($binary);
            @unlink($key);
        });
        file_put_contents($key, random_bytes(32));
        file_put_contents($file, json_encode([
            'callback' => 'https://example.test/fetchmail-oauth.php', 'token_dir' => dirname($key),
            'microsoft' => ['client_id' => 'id', 'client_secret' => 'secret'],
        ]));
        foreach (['fetchmail_validation_enabled' => 'YES', 'getmail_binary' => $binary,
            'fetchmail_allowed_endpoints' => 'outlook.office365.com:993', 'fetchmail_oauth_file' => $file,
            'fetchmail_password_key_file' => $key] as $name => $value) {
            $CONF[$name] = $value;
            \App\Support\Pfa\Config::write($name, $value);
        }
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $this->get('/edit.php?table=fetchmail')->assertOk()->assertSee('data-oauth-hosts="outlook.office365.com"', false);
        $this->post('/edit.php?table=fetchmail', ['value' => [
            'protocol' => 'IMAP', 'src_server' => 'outlook.office365.com', 'src_port' => '0',
            'src_user' => 'user@example.test', 'src_password' => '',
        ] + $this->formValues()])->assertRedirect('/list.php?table=fetchmail');
        $row = db_query_one("SELECT * FROM test_fetch_rules WHERE domain = 'allowed.test'");
        self::assertSame('oauth:pending', $row['src_password']);
        $id = (string) $row['id'];
        $this->post('/validate-fetchmail.php', compact('id'))->assertSessionHas('pfa.admin_errors',
            ['getmail6 is missing or cannot run. Contact the administrator.']);
        file_put_contents($binary, "#!/bin/sh\necho 'getmail 5.1'\n");
        chmod($binary, 0700);
        self::assertFalse(\App\Support\Pfa\FetchmailTransport::hasGetmail6($binary));
        file_put_contents($binary, "#!/bin/sh\necho 'getmail 6.18.13'\n");
        $response = $this->post('/validate-fetchmail.php', compact('id'));
        $url = $response->headers->get('Location');
        self::assertSame('login.microsoftonline.com', parse_url($url, PHP_URL_HOST));
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertStringContainsString('IMAP.AccessAsUser.All', $query['scope']);
        $this->get('/fetchmail-oauth.php?state=bad')->assertForbidden();
        $this->get('/fetchmail-oauth.php?state='.$query['state'])->assertForbidden();
        self::assertSame(0, (int) db_query_one('SELECT active FROM test_fetch_rules WHERE id = ?', [$id])['active']);
        self::assertSame(['getmail6 missing or not executable', 2],
            \App\Support\Pfa\FetchmailTransport::pollOAuth(['getmail_binary' => '/missing/getmail'], $row));
    }

    public function test_oauth_credentials_are_bound_to_the_rule_and_delivery_cleans_temporary_files(): void
    {
        $dir = $this->database.'.tokens';
        mkdir($dir, 0700);
        $client = ['token_dir' => $dir];
        $rule = ['id' => 1, 'src_user' => 'owner@example.test', 'mailbox' => self::OWNER,
            'src_server' => 'imap.gmail.com', 'protocol' => 'IMAP', 'usessl' => 1, 'src_port' => 993,
            'keep' => 1, 'fetchall' => 0, 'src_password' => 'oauth:'.bin2hex(random_bytes(24))];
        $key = random_bytes(32);
        $binary = $dir.'/getmail';
        $token = $dir.'/token';
        $path = \App\Support\Pfa\FetchmailOAuth::oauthPath($client, $rule);
        try {
            \App\Support\Pfa\FetchmailOAuth::storeRefresh($client, $rule, $key, 'fixture-refresh');
            self::assertStringNotContainsString('fixture-refresh', file_get_contents($path));
            self::assertSame('fixture-refresh', \App\Support\Pfa\FetchmailOAuth::readRefresh($client, $rule, $key));
            $config = \App\Support\Pfa\FetchmailTransport::getmailConfig($rule, [], $token);
            self::assertStringContainsString('imap_search = UNSEEN', $config);
            self::assertStringContainsString('delete = false', $config);
            file_put_contents($binary, <<<'SH'
#!/bin/sh
test "$1" = --getmaildir && test "$3" = --rcfile && test "$(cat "$2/token")" = fixture-access && grep -q 'use_xoauth2 = true' "$4"
SH);
            chmod($binary, 0700);
            self::assertSame(['getmail6 OK', 0], \App\Support\Pfa\FetchmailTransport::deliverOAuth($binary, $dir, $token, $config, 'fixture-access'));
            self::assertFileDoesNotExist($token);
            self::assertFileDoesNotExist($token.'.rc');
            $this->expectException(\RuntimeException::class);
            \App\Support\Pfa\FetchmailOAuth::readRefresh($client, ['mailbox' => self::OTHER] + $rule, $key);
        } finally {
            @unlink($path);
            @unlink($binary);
            @rmdir($dir);
        }
    }

    /** @return array<string, string> */
    private function formValues(): array
    {
        return [
            'mailbox' => self::OWNER, 'src_server' => 'pop.example.test', 'src_port' => '995',
            'src_auth' => 'password', 'src_user' => 'fixture user', 'src_password' => self::SECRET,
            'src_folder' => '', 'poll_time' => '10', 'fetchall' => '0', 'keep' => '0',
            'protocol' => 'POP3', 'usessl' => '1', 'sslcertck' => '1', 'active' => '1',
        ];
    }
}
