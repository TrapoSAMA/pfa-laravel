<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\Dkim;
use App\Support\Pfa\Dkimsigning;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DkimKeysTest extends TestCase
{
    private const PRIVATE_KEY = 'private-key-fixture';

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-dkim-');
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
            'database_tables' => ['dkim' => 'domain_keys'],
            'dkim' => 'YES',
            'dkim_all_admins' => 'YES',
            'dkim_struct_hook' => '',
            'logging' => true,
            'language_hook' => '',
            'modern_ui' => false,
            'page_size' => 2,
        ]);
        app(PostfixAdmin::class)->labels('en');
        ob_start();
        try {
            $upgraded = require base_path('scripts/pfa-schema.php');
        } finally {
            $output = ob_get_clean();
        }
        self::assertTrue($upgraded, (string) $output);

        foreach (['ALL', 'allowed.test', 'outside.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual'], throw_exceptions: true);
        }
        db_insert('admin', ['username' => 'scoped-admin', 'password' => 'unused', 'superadmin' => false], throw_exceptions: true);
        db_insert('admin', ['username' => 'global-admin', 'password' => 'unused', 'superadmin' => true], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'allowed.test'], ['created'], true);
        db_insert('domain_admins', ['username' => 'global-admin', 'domain' => 'ALL'], ['created'], true);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_key_operations_outside_http_preserve_key_data_and_signing_references(): void
    {
        $new = new Dkim(1, 'scoped-admin');
        $fields = $new->getStruct();
        $private = openssl_pkey_get_private($fields['private_key']['default']);
        self::assertNotFalse($private);
        $details = openssl_pkey_get_details($private);
        self::assertSame(2048, $details['bits']);
        self::assertSame(trim($details['key']), $fields['public_key']['default']);
        self::assertTrue($new->init(''));
        self::assertTrue($new->create('', [
            'domain_name' => 'allowed.test', 'selector' => 'one', 'description' => 'original',
            'private_key' => self::PRIVATE_KEY, 'public_key' => 'public-key-fixture',
        ])['saved']);
        $stored = db_query_one('SELECT * FROM test_domain_keys');
        $id = (string) $stored['id'];
        self::assertSame(self::PRIVATE_KEY, $stored['private_key']);

        $other = new Dkim(1, 'scoped-admin');
        self::assertTrue($other->init(''));
        self::assertFalse($other->set(['domain_name' => 'outside.test', 'selector' => 'one']));
        self::assertFalse($other->save());

        $key = new Dkim(0, 'scoped-admin');
        self::assertNotNull($key->find($id));
        self::assertTrue($key->update($id, ['description' => 'after edit'])['saved']);
        self::assertArrayNotHasKey('private_key', $key->search()[(int) $id]);
        self::assertSame([(int) $id => "allowed.test:one (after edit) [$id]"], $key->signingOptions());
        self::assertSame(self::PRIVATE_KEY, db_query_one('SELECT private_key FROM test_domain_keys')['private_key']);

        db_insert('dkim_signing', ['author' => 'allowed.test', 'dkim_id' => (int) $id], throw_exceptions: true);
        self::assertTrue($key->remove($id)['saved']);
        self::assertSame([], db_query_all('SELECT id FROM test_domain_keys'));
        self::assertSame([], db_query_all('SELECT id FROM test_dkim_signing'));
        $logs = db_query_all('SELECT domain, action, data FROM test_log');
        self::assertCount(3, $logs);
        self::assertContains(['domain' => 'allowed.test', 'action' => 'delete_dkim_entry', 'data' => 'after edit'], $logs);
        self::assertStringNotContainsString(self::PRIVATE_KEY, (string) json_encode($logs));
    }

    public function test_web_list_form_filter_csv_permissions_and_custom_fields(): void
    {
        global $CONF;
        db_connect()->exec("ALTER TABLE test_domain_keys ADD COLUMN x_note VARCHAR(255) NOT NULL DEFAULT ''");
        $CONF['dkim_struct_hook'] = static function (array $fields): array {
            $fields['x_note'] = \PFAHandler::pacol(1, 1, 1, 'text', '', '', 'hook default');
            $fields['x_note']['label'] = 'Custom note';

            return $fields;
        };
        foreach (['one', 'two', 'three'] as $selector) {
            db_insert('dkim', ['domain_name' => 'allowed.test', 'selector' => $selector, 'description' => 'Visible '.$selector, 'private_key' => self::PRIVATE_KEY], throw_exceptions: true);
        }
        db_insert('dkim', ['domain_name' => 'outside.test', 'selector' => 'one', 'description' => 'Outside key'], throw_exceptions: true);

        $this->withSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en', 'pfa.virtual.domain' => 'allowed.test']);
        $list = '/list.php?table=dkim';
        $filtered = $list.'&search[description]=Visible&searchmode[description]=CONT';
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($filtered)->assertOk()->assertSee('Visible one')->assertSee('Custom note')
                ->assertDontSee('Outside key')->assertDontSee(self::PRIVATE_KEY);
        }
        $this->get($filtered.'&limit=2')->assertOk()->assertSee('Visible two')->assertDontSee('Outside key');
        $csv = $this->get($list.'&output=csv')->assertOk()->streamedContent();
        self::assertStringContainsString('Visible two', $csv);
        self::assertStringNotContainsString(self::PRIVATE_KEY, $csv);
        self::assertStringNotContainsString('Outside key', $csv);

        $edit = '/edit.php?table=dkim';
        $this->get($edit)->assertOk()->assertSee('hook default')->assertDontSee('outside.test');
        $this->post($edit, ['value' => [
            'domain_name' => 'allowed.test', 'selector' => 'custom', 'description' => 'custom',
            'private_key' => self::PRIVATE_KEY, 'public_key' => 'public-key-fixture', 'x_note' => 'saved hook value',
        ]])->assertRedirect('/list.php?table=dkim');
        $created = db_query_one("SELECT id, x_note FROM test_domain_keys WHERE selector='custom'");
        self::assertSame('saved hook value', $created['x_note']);
        $this->get($edit.'&edit='.$created['id'])->assertOk()->assertSee('saved hook value');
        $this->post('/delete.php', ['table' => 'dkim', 'delete' => (string) $created['id']])->assertRedirect('/list.php?table=dkim');
        self::assertNull(db_query_one("SELECT id FROM test_domain_keys WHERE selector='custom'"));

        $outside = db_query_one("SELECT id FROM test_domain_keys WHERE domain_name='outside.test'");
        $this->get($edit.'&edit='.$outside['id'])->assertRedirect('/list.php?table=dkim');
        $this->post('/delete.php', ['table' => 'dkim', 'delete' => (string) $outside['id']])->assertRedirect('/list.php?table=dkim');
        self::assertNotNull(db_query_one("SELECT id FROM test_domain_keys WHERE domain_name='outside.test'"));
        $this->get($list.'&search[description]=Visible&searchmode[description]=invalid')->assertBadRequest();

        $CONF['dkim_all_admins'] = 'NO';
        $this->get($list)->assertForbidden();
        $this->withSession(['pfa.admin.username' => 'global-admin']);
        $this->get($list.'&reset_search=1&search[domain_name]=outside.test')->assertOk();
        $this->get($list.'&search[domain_name]=outside.test')->assertOk()->assertSee('Outside key');
        $CONF['dkim_all_admins'] = 'YES';
        $this->get($list.'&username=scoped-admin&search[domain_name]=outside.test')->assertOk()->assertDontSee('Outside key');

        app(PostfixAdmin::class)->labels('en');
        $signing = new Dkimsigning(1, 'scoped-admin');
        self::assertCount(3, $signing->getStruct()['dkim_id']['options']);
    }

    public function test_signing_operations_without_http_reuse_key_selection_and_author_scope(): void
    {
        [$first, $second, $outside] = $this->signingFixtures();
        $new = new Dkimsigning(1, 'scoped-admin');
        self::assertTrue($new->init(''));
        self::assertFalse($new->set(['author' => 'outside.test', 'dkim_id' => $first]));
        self::assertArrayHasKey('author', $new->errormsg);
        self::assertFalse($new->save());

        self::assertTrue($new->init(''));
        self::assertFalse($new->set(['author' => 'allowed.test', 'dkim_id' => $outside]));
        self::assertArrayHasKey('dkim_id', $new->errormsg);
        self::assertSame([], db_query_all('SELECT action FROM test_log'));

        self::assertTrue($new->init(''));
        self::assertTrue($new->create('', ['author' => 'member@allowed.test', 'dkim_id' => $first])['saved']);
        $rule = db_query_one('SELECT id, author, dkim_id FROM test_dkim_signing');
        $id = (string) $rule['id'];

        db_insert('dkim_signing', ['author' => 'outside.test', 'dkim_id' => $outside], throw_exceptions: true);
        $outsideRule = db_query_one("SELECT id FROM test_dkim_signing WHERE author = 'outside.test'");
        $signing = new Dkimsigning(0, 'scoped-admin');
        self::assertFalse($signing->init((string) $outsideRule['id']));
        self::assertFalse($signing->delete());

        self::assertSame('allowed.test:first', $signing->find($id)['__dkim_domain_selector']);
        self::assertFalse($signing->update((string) $outsideRule['id'], ['dkim_id' => $second])['saved']);
        self::assertTrue($signing->update($id, ['dkim_id' => $second])['saved']);
        $updated = db_query_one('SELECT author, dkim_id FROM test_dkim_signing WHERE id = ?', [$id]);
        self::assertSame('member@allowed.test', $updated['author']);
        self::assertSame($second, (int) $updated['dkim_id']);
        self::assertTrue($signing->remove($id)['saved']);
        self::assertSame(1, count(db_query_all('SELECT id FROM test_dkim_signing')));
        self::assertSame(3, count(db_query_all('SELECT id FROM test_domain_keys')));
        self::assertSame([
            ['', 'create_dkim_signing_entry', ''],
            ['', 'edit_dkim_entry', $id],
            ['member@allowed.test', 'delete_dkim_signing_entry', $id],
        ], array_map('array_values', db_query_all("SELECT domain, action, data FROM test_log ORDER BY timestamp, CASE action WHEN 'create_dkim_signing_entry' THEN 1 WHEN 'edit_dkim_entry' THEN 2 ELSE 3 END")));
    }

    public function test_signing_web_preserves_filters_pagination_csv_and_custom_fields(): void
    {
        global $CONF;
        [$first, $second, $outside] = $this->signingFixtures();
        db_connect()->exec("ALTER TABLE test_dkim_signing ADD COLUMN x_note VARCHAR(255) NOT NULL DEFAULT ''");
        $CONF['dkim_signing_struct_hook'] = static function (array $fields): array {
            $fields['x_note'] = \PFAHandler::pacol(1, 1, 1, 'text', '', '', 'hook default');
            $fields['x_note']['label'] = 'Rule note';

            return $fields;
        };
        foreach ([
            ['allowed.test', $first], ['member@allowed.test', $first], ['retired@allowed.test', $second],
            ['outside.test', $outside], ['retired@outside.test', $outside], ['neighbor@outside.test', $outside],
        ] as [$author, $key]) {
            db_insert('dkim_signing', ['author' => $author, 'dkim_id' => $key], throw_exceptions: true);
        }
        $this->withSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en', 'pfa.virtual.domain' => 'allowed.test']);
        $list = '/list.php?table=dkimsigning';
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($list)->assertOk()->assertSee('member@allowed.test')->assertSee('Rule note')
                ->assertDontSee('retired@allowed.test')->assertDontSee('retired@outside.test')->assertDontSee(self::PRIVATE_KEY);
        }
        $this->get($list.'&limit=999')->assertOk()->assertSee('retired@allowed.test')->assertDontSee('retired@outside.test');
        $filtered = $list.'&search[__dkim_description]=Key%20second&searchmode[__dkim_description]=CONT';
        $this->get($filtered)->assertOk()->assertSee('retired@allowed.test')->assertDontSee('member@allowed.test');
        $csv = $this->get($list.'&output=csv')->assertOk()->streamedContent();
        self::assertStringContainsString('retired@allowed.test', $csv);
        self::assertStringNotContainsString('outside.test', $csv);
        self::assertStringNotContainsString(self::PRIVATE_KEY, $csv);

        $edit = '/edit.php?table=dkimsigning';
        $this->get($edit)->assertOk()->assertSee('hook default')->assertSee('Key first')
            ->assertDontSee('Key outside')->assertDontSee(self::PRIVATE_KEY);
        $this->post($edit, ['value' => [
            'author' => 'member@allowed.test', 'dkim_id' => (string) $second, 'x_note' => 'custom rule',
        ]])->assertRedirect('/list.php?table=dkimsigning');
        $added = db_query_one("SELECT id FROM test_dkim_signing WHERE x_note = 'custom rule'");
        $this->get($edit.'&edit='.$added['id'])->assertOk()->assertSee('custom rule');
        $this->post('/delete.php', ['table' => 'dkimsigning', 'delete' => (string) $added['id']])->assertRedirect('/list.php?table=dkimsigning');
        self::assertNull(db_query_one("SELECT id FROM test_dkim_signing WHERE x_note = 'custom rule'"));

        $outsideRule = db_query_one("SELECT id FROM test_dkim_signing WHERE author = 'outside.test'");
        $this->get($edit.'&edit='.$outsideRule['id'])->assertRedirect('/list.php?table=dkimsigning');
        $this->post('/delete.php', ['table' => 'dkimsigning', 'delete' => (string) $outsideRule['id']])->assertRedirect('/list.php?table=dkimsigning');
        self::assertNotNull(db_query_one("SELECT id FROM test_dkim_signing WHERE author = 'outside.test'"));
        $CONF['dkim_all_admins'] = 'NO';
        $this->get($list)->assertForbidden();
    }

    /** @return array{int, int, int} */
    private function signingFixtures(): array
    {
        db_insert('mailbox', [
            'username' => 'member@allowed.test', 'name' => 'Member', 'local_part' => 'member',
            'domain' => 'allowed.test', 'password' => 'fixture', 'maildir' => 'allowed.test/member/',
        ], throw_exceptions: true);
        foreach ([['first', 'allowed.test'], ['second', 'allowed.test'], ['outside', 'outside.test']] as [$selector, $domain]) {
            db_insert('dkim', [
                'domain_name' => $domain, 'selector' => $selector,
                'description' => 'Key '.$selector, 'private_key' => self::PRIVATE_KEY,
            ], throw_exceptions: true);
        }

        [$first, $second, $outside] = array_column(db_query_all('SELECT id FROM test_domain_keys ORDER BY id'), 'id');

        return [(int) $first, (int) $second, (int) $outside];
    }
}
