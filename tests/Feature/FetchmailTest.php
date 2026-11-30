<?php

declare(strict_types=1);

namespace Tests\Feature;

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

    public function test_direct_operations_keep_credentials_compatible_and_enforce_mailbox_scope(): void
    {
        $new = new Fetchmail(1, 'scoped-admin');
        $values = $this->formValues();
        foreach ([
            'mailbox' => self::OTHER, 'src_server' => 'not a hostname', 'src_user' => '',
            'src_password' => '', 'poll_time' => '0', 'protocol' => 'unsupported', 'src_auth' => 'unsupported',
        ] as $field => $bad) {
            self::assertTrue($new->init(''));
            self::assertFalse($new->set([$field => $bad] + $values));
            self::assertArrayHasKey($field, $new->errormsg);
            self::assertFalse($new->save());
        }
        self::assertSame([], db_query_all('SELECT id FROM test_fetch_rules'));

        self::assertTrue($new->init(''));
        self::assertTrue($new->set($values + ['domain' => 'outside.test', 'mda' => 'ignored']));
        self::assertTrue($new->save());
        $row = db_query_one('SELECT * FROM test_fetch_rules');
        $id = (string) $row['id'];
        self::assertSame('allowed.test', $row['domain']);
        self::assertSame(self::SECRET, base64_decode($row['src_password'], true));
        self::assertSame('', $row['mda']);

        $job = new Fetchmail(0, 'scoped-admin');
        self::assertTrue($job->init($id));
        self::assertArrayNotHasKey('src_password', $job->result());
        self::assertTrue($job->set(['src_folder' => 'INBOX']));
        self::assertTrue($job->save());
        self::assertTrue($job->init($id));
        self::assertTrue($job->set(['src_password' => '', 'poll_time' => '12']));
        self::assertTrue($job->save());
        self::assertSame($row['src_password'], db_query_one('SELECT src_password FROM test_fetch_rules')['src_password']);

        self::assertTrue($job->init($id));
        self::assertTrue($job->set(['src_password' => 'new fixture secret']));
        self::assertTrue($job->save());
        self::assertSame(base64_encode('new fixture secret'), db_query_one('SELECT src_password FROM test_fetch_rules')['src_password']);
        self::assertTrue($job->delete());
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
            $fields['x_note'] = \PFAHandler::pacol(1, 1, 1, 'text', '', '', 'hook default');
            $fields['x_note']['label'] = 'Job note';

            return $fields;
        };
        $outside = new Fetchmail(1);
        self::assertTrue($outside->init(''));
        self::assertTrue($outside->set(['mailbox' => self::OTHER, 'src_user' => 'Outside source'] + $this->formValues()));
        self::assertTrue($outside->save());

        $this->withSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en', 'pfa.virtual.domain' => 'allowed.test']);
        $form = '/edit.php?table=fetchmail';
        $list = '/list.php?table=fetchmail';
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($form.'&mailbox='.rawurlencode(self::OWNER))->assertOk()->assertSee('Job note')
                ->assertSee('value="'.self::OWNER.'" selected', false)->assertDontSee(self::OTHER)
                ->assertDontSee('value[mda]', false);
        }
        $this->post($form, ['value' => $this->formValues() + ['x_note' => 'Scoped job', 'mda' => 'ignored']])
            ->assertRedirect($list);
        $row = db_query_one("SELECT * FROM test_fetch_rules WHERE domain='allowed.test'");
        self::assertSame('Scoped job', $row['x_note']);
        self::assertSame('', $row['mda']);

        $this->get($list.'&search[x_note]=Scoped&searchmode[x_note]=CONT')->assertOk()->assertSee('Scoped job')
            ->assertDontSee('Outside source')->assertDontSee($row['src_password']);
        $csv = $this->get($list.'&output=csv')->assertOk()->streamedContent();
        self::assertStringContainsString('Scoped job', $csv);
        self::assertStringNotContainsString('Outside source', $csv);
        self::assertStringNotContainsString($row['src_password'], $csv);

        $id = (string) $row['id'];
        $this->get($form.'&edit='.$id)->assertOk()->assertDontSee($row['src_password']);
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
