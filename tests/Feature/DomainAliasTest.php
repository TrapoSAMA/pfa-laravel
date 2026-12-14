<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\DomainAliasCli;
use App\Support\DomainAliases;
use App\Support\Pfa\AccountField;
use App\Support\PostfixAdmin;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DomainAliasTest extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        parent::setUp();

        $database = tempnam(sys_get_temp_dir(), 'pfa-domain-alias-');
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
            'database_tables' => ['alias_domain' => 'domain_redirect'],
            'alias_domain' => true,
            'logging' => true,
            'language_hook' => '',
            'modern_ui' => false,
        ]);

        $backend = app(PostfixAdmin::class);
        $backend->labels('en');
        ob_start();
        try {
            $upgraded = require base_path('scripts/pfa-schema.php');
        } finally {
            $schemaOutput = ob_get_clean();
        }
        self::assertTrue($upgraded, (string) $schemaOutput);

        foreach (['ALL', 'source.test', 'target.test', 'other.test', 'spare.test', 'outside.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual'], throw_exceptions: true);
        }
        foreach (['domain-admin', 'global-admin', 'disabled-admin'] as $admin) {
            db_insert('admin', [
                'username' => $admin,
                'password' => 'unused',
                'superadmin' => $admin === 'global-admin',
                'active' => $admin !== 'disabled-admin',
            ], throw_exceptions: true);
        }
        foreach (['source.test', 'target.test', 'other.test', 'spare.test'] as $domain) {
            db_insert('domain_admins', ['username' => 'domain-admin', 'domain' => $domain], ['created'], true);
        }
        db_insert('domain_admins', ['username' => 'global-admin', 'domain' => 'ALL'], ['created'], true);

        $this->withPortalSession([
            'pfa.admin.username' => 'domain-admin',
            'pfa.language' => 'en',
            'pfa.virtual.domain' => 'target.test',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }

        parent::tearDown();
    }

    public function test_domain_admin_can_manage_an_alias_in_both_interface_modes(): void
    {
        global $CONF;

        $this->get('/edit.php?table=aliasdomain&target_domain=target.test')
            ->assertOk()
            ->assertSee('value="target.test" selected', false)
            ->assertDontSee('outside.test');
        $this->post('/edit.php?table=aliasdomain', ['value' => [
            'alias_domain' => 'SOURCE.TEST',
            'target_domain' => 'target.test',
            'description' => 'A & B',
        ]])->assertRedirect('/list-virtual.php?domain=target.test')->assertSessionHas('pfa.admin_messages.success');

        $original = db_query_one('SELECT * FROM test_domain_redirect');
        self::assertSame('source.test', $original['alias_domain']);
        self::assertSame(1, (int) $original['active']);
        self::assertSame($original['created'], $original['modified']);

        $list = '/list-virtual.php?domain=target.test&tab=alias_domain';
        $this->get($list)->assertOk()->assertSee('A &amp; B', false)
            ->assertSee('table-striped')->assertSee('editactive.php');
        $classicCsv = $this->get($list.'&export=aliasdomain')->assertOk()->streamedContent();
        self::assertStringContainsString('source.test,target.test,"A & B",1', $classicCsv);

        $CONF['modern_ui'] = true;
        $this->get($list)->assertOk()->assertSee('badge rounded-pill');
        self::assertSame($classicCsv, $this->get($list.'&export=aliasdomain')->assertOk()->streamedContent());
        $this->get('/edit.php?table=aliasdomain')->assertOk()->assertSee('row gx-0 gx-md-3');
        $this->get('/edit.php?table=aliasdomain&edit=source.test')->assertOk()->assertSee('A &amp; B', false);

        $this->post('/edit.php?table=aliasdomain&edit=source.test', ['value' => [
            'alias_domain' => 'other.test',
            'target_domain' => 'other.test',
        ]])->assertRedirect()->assertSessionHas('pfa.admin_messages.success');
        $this->post('/editactive.php', ['table' => 'aliasdomain', 'id' => 'source.test', 'active' => '0'])
            ->assertRedirect()->assertSessionHas('pfa.admin_messages.success');

        $edited = db_query_one('SELECT * FROM test_domain_redirect');
        self::assertSame('source.test', $edited['alias_domain']);
        self::assertSame('other.test', $edited['target_domain']);
        self::assertSame('A & B', $edited['description']);
        self::assertSame($original['created'], $edited['created']);
        self::assertSame(0, (int) $edited['active']);

        $this->post('/delete.php', ['table' => 'aliasdomain', 'delete' => 'source.test'])->assertRedirect();
        self::assertNull(db_query_one('SELECT * FROM test_domain_redirect'));
        $this->post('/delete.php', ['table' => 'aliasdomain', 'delete' => 'source.test'])
            ->assertRedirect()->assertSessionHas('pfa.admin_errors.alias_domain');
        self::assertSame([
            ['create_alias_domain', 'source.test'],
            ['edit_alias_domain', 'source.test'],
            ['edit_alias_domain', 'source.test'],
            ['delete_alias_domain', 'other.test'],
        ], array_map('array_values', db_query_all('SELECT action, data FROM test_log ORDER BY rowid')));
    }

    public function test_only_superadmins_can_create_a_source_from_the_compact_alias_form(): void
    {
        global $CONF;
        $CONF['emailcheck_resolve_domain'] = false;
        $form = '/edit.php?table=aliasdomain';
        $values = [
            'alias_domain' => 'NEW-SOURCE.TEST',
            'target_domain' => 'target.test',
            'description' => 'Created together',
            'active' => '0',
        ];

        $this->get($form)->assertOk()->assertDontSee('name="create_domain_alias_source"', false);
        $this->post($form, ['value' => $values])->assertOk()->assertSee('role="alert"', false);
        self::assertEmpty(db_query_one("SELECT domain FROM test_domain WHERE domain = 'new-source.test'"));

        db_connect()->exec("DELETE FROM test_domain WHERE domain NOT IN ('ALL', 'target.test')");
        $this->withPortalSession(['pfa.admin.username' => 'global-admin']);
        $this->get($form)->assertOk()
            ->assertSee('name="create_domain_alias_source"', false)
            ->assertSee('name="value[alias_domain]"', false)
            ->assertSee('value="target.test"', false)
            ->assertDontSee('name="value[mailboxes]"', false);

        $this->post($form, ['value' => $values])->assertOk()->assertSee('role="alert"', false);
        $this->post($form, [
            'value' => $values,
            'create_domain_alias_source' => '1',
            'new_domain_alias_source' => $values['alias_domain'],
        ])->assertRedirect()->assertSessionHas('pfa.admin_messages.success');
        $alias = db_query_one("SELECT * FROM test_domain_redirect WHERE alias_domain = 'new-source.test'");
        self::assertSame('target.test', $alias['target_domain']);
        self::assertSame('Created together', $alias['description']);
        self::assertSame(0, (int) $alias['active']);
        self::assertNotEmpty(db_query_one("SELECT domain FROM test_domain WHERE domain = 'new-source.test'"));
        self::assertEmpty(db_query_one("SELECT address FROM test_alias WHERE domain = 'new-source.test'"));
    }

    public function test_domain_creation_can_switch_to_an_alias_without_saving_the_domain(): void
    {
        global $CONF;

        $form = '/edit.php?table=domain';
        $input = ['switch_to_domain_alias' => '1', 'value' => ['domain' => 'shortcut.test']];

        $this->post($form, $input)->assertForbidden();
        $this->withPortalSession(['pfa.admin.username' => 'global-admin']);
        $this->get($form)->assertOk()
            ->assertSeeInOrder(['id="field-domain"', 'type="checkbox" id="switch-to-domain-alias"', 'class="domain-create-only-field', 'id="field-default_aliases"'], false)
            ->assertSee('Create as a domain alias');
        $response = $this->post($form, $input)->assertRedirect();
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertSee('value="1" checked', false)
            ->assertSee('value="shortcut.test"', false);
        self::assertEmpty(db_query_one("SELECT domain FROM test_domain WHERE domain = 'shortcut.test'"));

        $CONF['alias_domain'] = false;
        $this->get($form)->assertOk()->assertDontSee('name="switch_to_domain_alias"', false);
        $this->post($form, $input)->assertForbidden();
    }

    public function test_failed_alias_writes_roll_back_new_domain_and_skip_creation_script(): void
    {
        global $CONF;
        $CONF['emailcheck_resolve_domain'] = false;
        $scriptMarker = $this->database.'.domain-created';
        $CONF['domain_postcreation_script'] = 'touch '.escapeshellarg($scriptMarker).' && true';
        $this->withPortalSession(['pfa.admin.username' => 'global-admin']);

        try {
            $form = '/edit.php?table=aliasdomain';
            $input = [
                'create_domain_alias_source' => '1',
                'new_domain_alias_source' => 'rollback.test',
                'value' => ['target_domain' => 'missing.test'],
            ];
            $this->post($form, $input)->assertOk()->assertSee('role="alert"', false);

            db_connect()->exec("CREATE TRIGGER reject_domain_redirect BEFORE INSERT ON test_domain_redirect BEGIN SELECT RAISE(ABORT, 'fixture'); END");
            $input['value']['target_domain'] = 'target.test';
            $this->post($form, $input)->assertOk()->assertSee('role="alert"', false);

            self::assertEmpty(db_query_one("SELECT domain FROM test_domain WHERE domain = 'rollback.test'"));
            self::assertEmpty(db_query_one("SELECT alias_domain FROM test_domain_redirect WHERE alias_domain = 'rollback.test'"));
            self::assertFileDoesNotExist($scriptMarker);
        } finally {
            if (is_file($scriptMarker)) {
                unlink($scriptMarker);
            }
        }
    }

    public function test_alias_validation_and_admin_scope_apply_before_writing(): void
    {
        db_insert('alias_domain', ['alias_domain' => 'outside.test', 'target_domain' => 'target.test', 'description' => 'Unassigned alias fixture'], throw_exceptions: true);
        db_insert('alias_domain', ['alias_domain' => 'source.test', 'target_domain' => 'target.test', 'description' => 'Assigned alias fixture'], throw_exceptions: true);

        $list = '/list-virtual.php?domain=target.test&tab=alias_domain';
        $this->get($list)->assertOk()->assertSee('Assigned alias fixture')->assertDontSee('Unassigned alias fixture');
        self::assertStringNotContainsString('outside.test', $this->get($list.'&export=aliasdomain')->assertOk()->streamedContent());

        $create = '/edit.php?table=aliasdomain';
        foreach ([
            ['source.test', 'other.test'],
            ['outside.test', 'other.test'],
            ['other.test', 'outside.test'],
            ['other.test', 'other.test'],
            ['target.test', 'other.test'],
            ['other.test', 'source.test'],
            ['other.test', ''],
        ] as [$source, $target]) {
            $this->post($create, ['value' => ['alias_domain' => $source, 'target_domain' => $target]])
                ->assertOk()->assertViewHas('errors', fn (array $errors): bool => $errors !== []);
        }
        $this->post($create, ['value' => ['alias_domain' => ['other.test']]])->assertBadRequest();
        $this->post($create.'&edit=source.test', ['value' => ['target_domain' => '']])
            ->assertOk()->assertViewHas('errors', fn (array $errors): bool => $errors !== []);
        $this->post('/editactive.php', ['table' => 'aliasdomain', 'id' => 'outside.test', 'active' => '0'])
            ->assertRedirect()->assertSessionHas('pfa.admin_errors.alias_domain');
        $this->post('/delete.php', ['table' => 'aliasdomain', 'delete' => 'outside.test'])
            ->assertRedirect()->assertSessionHas('pfa.admin_errors.alias_domain');
        $this->get($create.'&edit=outside.test')->assertRedirect()->assertSessionHas('pfa.admin_errors.alias_domain');

        self::assertCount(2, db_query_all('SELECT * FROM test_domain_redirect'));
        self::assertSame([], db_query_all('SELECT * FROM test_log'));

        $this->withPortalSession(['pfa.admin.username' => 'global-admin'])->get($list)->assertOk()->assertSee('Unassigned alias fixture');
        $this->withPortalSession(['pfa.admin.username' => 'disabled-admin'])->get($create)->assertRedirect('/login.php');
        $this->withPortalSession(['pfa.admin.username' => 'global-admin']);
        $pending = session()->pull('pfa.admin');
        $this->withSession(['pfa.admin_pending' => $pending])->get($create)->assertRedirect('/login-mfa.php');
    }

    public function test_generic_list_preserves_search_pagination_export_and_admin_scope(): void
    {
        global $CONF;
        $CONF['page_size'] = 2;
        foreach ([
            ['other.test', 'Shared other', false],
            ['source.test', 'Shared source', true],
            ['spare.test', 'Shared spare', true],
            ['outside.test', 'Shared outside', true],
        ] as [$domain, $description, $active]) {
            db_insert('alias_domain', [
                'alias_domain' => $domain,
                'target_domain' => 'target.test',
                'description' => $description,
                'active' => $active,
            ], throw_exceptions: true);
        }

        $list = '/list.php?table=aliasdomain';
        $matched = $list.'&search[_]=target.test&search[description]=Shared&searchmode[description]=CONT';
        $first = $this->get($matched)->assertOk()
            ->assertSee('Shared other')->assertSee('Shared source')->assertDontSee('Shared spare')
            ->assertDontSee('Shared outside');
        $rows = $first->viewData('rows');
        self::assertSame(0, $rows['other.test']['active']);

        $this->get($matched.'&limit=99')->assertOk()
            ->assertSee('Shared spare')->assertDontSee('Shared other')->assertDontSee('Shared outside');
        $csv = $this->get($list.'&output=csv')->assertOk()->streamedContent();
        self::assertStringContainsString('Shared other', $csv);
        self::assertStringContainsString('Shared spare', $csv);
        self::assertStringNotContainsString('Shared outside', $csv);

        $inactive = $this->get($list.'&search[active]=0')->assertOk();
        self::assertSame(['other.test'], array_keys($inactive->viewData('rows')));
        $this->get($list.'&reset_search=1')->assertOk()->assertSee('Shared source');

        $this->withPortalSession(['pfa.admin.username' => 'global-admin']);
        $this->get($list.'&search[alias_domain]=outside.test')->assertOk()->assertSee('Shared outside');
        $this->get($list.'&username=domain-admin&search[alias_domain]=outside.test')->assertOk()->assertDontSee('Shared outside');
    }

    public function test_custom_alias_fields_work_in_the_form_list_csv_and_cli(): void
    {
        global $CONF;
        db_connect()->exec("ALTER TABLE test_domain_redirect ADD COLUMN x_note VARCHAR(255) NOT NULL DEFAULT 'database default'");
        db_connect()->exec('ALTER TABLE test_domain_redirect ADD COLUMN x_enabled INTEGER NOT NULL DEFAULT 0');
        db_connect()->exec('CREATE TABLE test_alias_extra (source_name VARCHAR(255) PRIMARY KEY, note VARCHAR(255) NOT NULL)');
        db_execute('INSERT INTO test_alias_extra (source_name, note) VALUES (?, ?)', ['source.test', 'joined note'], true);
        $CONF['alias_domain_struct_hook'] = static function (array $fields): array {
            $fields['description']['label'] = 'Custom description';
            $fields['x_note'] = AccountField::define(1, 1, 1, 'text', 'Custom note', '', 'hook default');
            $fields['x_enabled'] = AccountField::define(1, 1, 1, 'bool', 'Custom enabled', '', 1);
            $fields['x_computed'] = AccountField::define(0, 0, 1, 'vtxt', 'Computed', '', dont_write_to_db: 1, select: 'test_alias_extra.note AS x_computed',
                extrafrom: 'LEFT JOIN test_alias_extra ON test_alias_extra.source_name = test_domain_redirect.alias_domain');
            $fields['x_note']['label'] = 'Custom note';
            $fields['x_enabled']['label'] = 'Custom enabled';
            $fields['x_computed']['label'] = 'Computed';

            return $fields;
        };

        $form = '/edit.php?table=aliasdomain';
        $this->get($form)->assertOk()->assertSee('Custom description')->assertSee('hook default');
        $this->post($form, ['value' => ['alias_domain' => 'source.test', 'target_domain' => 'target.test']])
            ->assertRedirect()->assertSessionHas('pfa.admin_messages.success');
        $row = db_query_one('SELECT x_note, x_enabled FROM test_domain_redirect');
        self::assertSame('hook default', $row['x_note']);
        self::assertSame(1, (int) $row['x_enabled']);

        $edit = $form.'&edit=source.test';
        $CONF['modern_ui'] = true;
        $this->get($edit)->assertOk()->assertSee('hook default');
        $this->post($edit, ['value' => ['x_note' => 'web edit', 'x_enabled' => '0', 'x_computed' => 'ignored']])
            ->assertRedirect()->assertSessionHas('pfa.admin_messages.success');
        $list = '/list.php?table=aliasdomain&search[x_note]=web%20edit&search[x_computed]=joined%20note';
        $this->get($list)->assertOk()->assertSee('Custom note')->assertSee('web edit')->assertSee('joined note');
        self::assertStringContainsString('web edit', $this->get($list.'&output=csv')->assertOk()->streamedContent());

        $cli = new DomainAliasCli;
        self::assertTrue($cli->update('source.test', ['x_note' => 'CLI edit', 'x_enabled' => '1'])['saved']);
        $row = $cli->find('source.test');
        self::assertSame('CLI edit', $row['x_note']);
        self::assertSame(1, $row['x_enabled']);

        $hook = $CONF['alias_domain_struct_hook'];
        $CONF['alias_domain_struct_hook'] = static function (array $fields) use ($hook): array {
            $fields = $hook($fields);
            $fields['_can_edit']['select'] = '0 AS _can_edit';
            $fields['_can_delete']['select'] = '0 AS _can_delete';

            return $fields;
        };
        $this->post($edit, ['value' => ['x_note' => 'blocked']])->assertForbidden();
        $this->post('/editactive.php', ['table' => 'aliasdomain', 'id' => 'source.test', 'active' => '0'])->assertForbidden();
        $this->post('/delete.php', ['table' => 'aliasdomain', 'delete' => 'source.test'])->assertForbidden();
        self::assertSame('CLI edit', db_query_one('SELECT x_note FROM test_domain_redirect')['x_note']);
    }

    public function test_invalid_search_mode_is_a_service_error_and_an_http_bad_request(): void
    {
        $this->get('/list.php?table=aliasdomain&search[description]=test&searchmode[description]=invalid')
            ->assertBadRequest();

        $this->expectException(InvalidArgumentException::class);
        app(DomainAliases::class)->filteredList(['source.test'], ['description' => 'test'], ['description' => 'invalid']);
    }

    public function test_active_status_can_be_changed_and_validated_without_http(): void
    {
        db_insert('alias_domain', [
            'alias_domain' => 'source.test',
            'target_domain' => 'target.test',
            'description' => '',
            'active' => true,
        ], throw_exceptions: true);

        $aliases = app(DomainAliases::class);
        [$messages, $errors] = $aliases->setActive(['source.test'], 'source.test', 0);
        self::assertArrayHasKey('success', $messages);
        self::assertSame([], $errors);
        self::assertSame(0, $aliases->find(['source.test'], 'source.test')['active']);

        $this->post('/editactive.php', ['table' => 'aliasdomain', 'id' => 'source.test', 'active' => 'invalid'])
            ->assertBadRequest();

        global $CONF;
        $CONF['alias_domain_struct_hook'] = static function (array $fields): array {
            unset($fields['active']);

            return $fields;
        };
        $this->post('/editactive.php', ['table' => 'aliasdomain', 'id' => 'source.test', 'active' => '1'])
            ->assertBadRequest();

        $this->expectException(InvalidArgumentException::class);
        $aliases->setActive(['source.test'], 'source.test', '1');
    }
}
