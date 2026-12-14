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

    public function test_standalone_fetchmail_script_matches_the_application_runner(): void
    {
        self::assertFileEquals(base_path('app/Support/Pfa/FetchmailRunner.php'), base_path('scripts/fetchmail.php'));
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
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($form.'&mailbox='.rawurlencode(self::OWNER))->assertOk()->assertSee('Job note')
                ->assertSee('value="'.self::OWNER.'" selected', false)->assertDontSee(self::OTHER)
                ->assertDontSee('value[mda]', false)
                ->assertSeeInOrder(['data-fetchmail-connection', 'value[protocol]', 'value[usessl]', 'value[src_port]', '</fieldset>', 'value[src_user]'], false);
        }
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
            ->assertSee('data-delete-confirm="Do you really want to delete the fetchmail job '.self::OWNER.'?"', false)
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
            self::assertSame(self::SECRET, \PostfixAdmin\Fetchmail\decodePassword($row['src_password'], $keyFile));
            self::assertSame(self::SECRET, \PostfixAdmin\Fetchmail\decodePassword(base64_encode(self::SECRET), $keyFile));
            self::assertTrue(\PostfixAdmin\Fetchmail\destinationAllowed($row, 'pop.example.test:995'));
            self::assertFalse(\PostfixAdmin\Fetchmail\destinationAllowed($row, 'pop.example.test:110'));
            self::assertSame('unsupported', \PostfixAdmin\Fetchmail\checkConnection($row, '/unused', '', $keyFile));
        } finally {
            unlink($keyFile);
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
