<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\MailboxName;
use App\Support\Pfa\Config;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailboxNameTest extends TestCase
{
    private const OWNER = 'first@example.test';

    private const OTHER = 'second@other.test';

    private const EDIT = '/users/edit.php?table=mailboxname&edit='.self::OWNER;

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-mailbox-name-');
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
            'database_tables' => ['mailbox' => 'accounts'],
            'edit_mailbox_name' => ['example.test'],
            'mailbox_postedit_script' => '',
            'mailbox_struct_hook' => '',
            'logging' => true,
            'language_hook' => '',
            'modern_ui' => false,
        ]);

        app(PostfixAdmin::class)->labels('en');
        ob_start();
        try {
            $upgraded = require base_path('scripts/pfa-schema.php');
        } finally {
            $schemaOutput = ob_get_clean();
        }
        self::assertTrue($upgraded, (string) $schemaOutput);

        foreach (['example.test', 'other.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual'], throw_exceptions: true);
        }
        foreach ([self::OWNER, self::OTHER] as $account) {
            [$local, $domain] = explode('@', $account, 2);
            db_insert('mailbox', [
                'username' => $account, 'name' => $local, 'password' => 'fixture',
                'maildir' => "$domain/$local/", 'local_part' => $local, 'domain' => $domain,
                'quota' => 4096, 'active' => true,
            ], throw_exceptions: true);
        }
        db_insert('alias', ['address' => self::OWNER, 'goto' => self::OWNER, 'domain' => 'example.test'], throw_exceptions: true);
        db_insert('admin', ['username' => 'test-admin', 'password' => 'fixture'], throw_exceptions: true);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }

        parent::tearDown();
    }

    public function test_virtual_mailbox_csv_preserves_structured_search_and_domain_scope(): void
    {
        db_insert('domain_admins', ['username' => 'test-admin', 'domain' => 'example.test'], ['created'], true);
        $inactive = 'inactive@example.test';
        db_insert('mailbox', [
            'username' => $inactive, 'name' => 'Inactive fixture', 'password' => 'fixture',
            'maildir' => 'example.test/inactive/', 'local_part' => 'inactive', 'domain' => 'example.test',
            'quota' => 4096, 'active' => false,
        ], throw_exceptions: true);

        $this->withPortalSession(['pfa.admin.username' => 'test-admin', 'pfa.language' => 'en']);

        foreach ([
            [['active' => '1'], [self::OWNER]],
            [['active' => '0'], [$inactive]],
            [['username' => self::OWNER], [self::OWNER]],
            [['_' => 'fixture', 'username' => $inactive, 'active' => '0'], [$inactive]],
            [['username' => self::OTHER, 'active' => '1'], []],
        ] as [$filters, $expected]) {
            $list = $this->get('/list-virtual.php?'.http_build_query([
                'domain' => '*', 'tab' => 'mailbox', 'search' => $filters,
            ]))->assertOk();
            self::assertSame($expected, array_column($list->viewData('mailboxes'), 'username'));

            self::assertSame(1, preg_match('/href="([^"]*export=mailbox[^"]*)"/', $list->getContent(), $match));
            $url = html_entity_decode($match[1], ENT_QUOTES);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame($filters, $query['search']);

            $csv = $this->get($url)->assertOk()->streamedContent();
            $lines = preg_split('/\r?\n/', trim($csv));
            $usernames = array_map(fn (string $line): string => str_getcsv($line, escape: '')[0], array_slice($lines, 2));
            self::assertSame($expected, $usernames);
        }
    }

    public function test_direct_operation_preserves_scope_data_validation_and_audit(): void
    {
        $name = app(MailboxName::class);
        $this->assertNull($name->find(self::OWNER, self::OTHER));
        $this->assertNull($name->find(self::OTHER, self::OTHER));
        $this->assertSame('first', $name->find(self::OWNER, strtoupper(self::OWNER))['name']);

        db_execute('UPDATE test_accounts SET modified = ? WHERE username = ?', ['2000-01-01 00:00:00', self::OWNER], true);
        $original = db_query_one('SELECT * FROM test_accounts WHERE username = ?', [self::OWNER]);
        $alias = db_query_one('SELECT * FROM test_alias WHERE address = ?', [self::OWNER]);
        foreach ([[self::OTHER, 'Other'], [self::OWNER, "Invalid\nname"], [self::OWNER, str_repeat('é', 256)]] as [$id, $value]) {
            [$messages, $errors] = $name->update(self::OWNER, $id, $value);
            self::assertSame([], $messages);
            self::assertNotEmpty($errors);
        }
        self::assertSame([], db_query_all('SELECT * FROM test_log'));

        $displayName = str_repeat('é', 255);
        [$messages, $errors] = $name->update(self::OWNER, self::OWNER, $displayName);
        self::assertNotEmpty($messages);
        self::assertSame([], $errors);
        $updated = db_query_one('SELECT * FROM test_accounts WHERE username = ?', [self::OWNER]);
        self::assertSame($displayName, $updated['name']);
        self::assertNotSame($original['modified'], $updated['modified']);
        unset($original['name'], $original['modified'], $updated['name'], $updated['modified']);
        self::assertSame($original, $updated);
        self::assertSame($alias, db_query_one('SELECT * FROM test_alias WHERE address = ?', [self::OWNER]));
        $log = db_query_one('SELECT username, domain, action, data FROM test_log');
        self::assertStringStartsWith(self::OWNER.' (', $log['username']);
        self::assertSame(['example.test', 'edit_mailbox', self::OWNER], [$log['domain'], $log['action'], $log['data']]);

        $name->update(self::OWNER, self::OWNER, '');
        self::assertSame('', $name->find(self::OWNER, self::OWNER)['name']);
    }

    public function test_existing_form_navigation_and_hook_limits_in_both_layouts(): void
    {
        global $CONF;
        $this->withPortalSession(['pfa.mailbox.username' => self::OWNER, 'pfa.language' => 'en']);
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get('/users/main.php')->assertOk()->assertSee('table=mailboxname');
            $this->get(self::EDIT)->assertOk()->assertSee('value[name]', false)->assertDontSee('value[quota]', false)
                ->assertViewHas('canReset', false);
        }
        $this->post(self::EDIT, ['value' => ['name' => 'Updated', 'quota' => '1', 'username' => self::OTHER]])
            ->assertRedirect('/users/main.php')->assertSessionHas('pfa.admin_messages');
        self::assertSame('Updated', db_query_one('SELECT name FROM test_accounts WHERE username = ?', [self::OWNER])['name']);
        self::assertSame(4096, (int) db_query_one('SELECT quota FROM test_accounts WHERE username = ?', [self::OWNER])['quota']);
        $this->post(self::EDIT, ['reset_totp' => '1'])->assertForbidden();
        $this->post(self::EDIT, ['value' => ['name' => ['invalid']]])->assertBadRequest();
        $this->get('/users/edit.php?table=mailboxname&edit='.self::OTHER)->assertRedirect('/users/main.php');
        $this->get('/users/edit.php?table=mailboxname')->assertForbidden();
        $this->withPortalSession(['pfa.admin.username' => 'test-admin'])->get('/edit.php?table=mailboxname&edit='.self::OWNER)->assertForbidden();

        $CONF['mailbox_struct_hook'] = static function (array $fields): array {
            $fields['name']['label'] = 'Custom display name';
            $fields['_can_edit']['select'] = '0 AS _can_edit';

            return $fields;
        };
        $this->get(self::EDIT)->assertOk()->assertSee('Custom display name')->assertViewHas('canEdit', false);
        $this->post(self::EDIT, ['value' => ['name' => 'Denied']])->assertForbidden();

        $CONF['edit_mailbox_name'] = 'NO';
        $this->get('/users/main.php')->assertOk()->assertDontSee('table=mailboxname');
        $this->get(self::EDIT)->assertRedirect('/users/main.php');
        $CONF['edit_mailbox_name'] = 'YES';
        db_execute('UPDATE test_accounts SET active = ? WHERE username = ?', [false, self::OWNER], true);
        $this->get(self::EDIT)->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
    }

    public function test_postedit_script_keeps_argument_order_and_failure_is_a_warning(): void
    {
        $script = $this->database.'.sh';
        $args = $this->database.'.args';
        $log = $this->database.'.log';
        $previousLog = ini_set('error_log', $log);
        $body = '#!/bin/sh'."\n".'printf "%s\n" "$@" > '.escapeshellarg($args)."\n";
        Config::write('mailbox_postedit_script', '/bin/sh '.escapeshellarg($script));
        $name = app(MailboxName::class);
        try {
            file_put_contents($script, $body);
            [$messages, $warnings] = $name->update(self::OWNER, self::OWNER, 'Script success');
            self::assertNotEmpty($messages);
            self::assertSame([], $warnings);
            self::assertSame([self::OWNER, 'example.test', 'example.test/first/', '4096'], file($args, FILE_IGNORE_NEW_LINES));

            file_put_contents($script, $body."exit 7\n");
            [$messages, $warnings] = $name->update(self::OWNER, self::OWNER, 'Still saved');
            self::assertNotEmpty($messages);
            self::assertCount(1, $warnings);
            self::assertSame('Still saved', $name->find(self::OWNER, self::OWNER)['name']);
            self::assertCount(2, db_query_all('SELECT action FROM test_log'));
        } finally {
            ini_set('error_log', (string) $previousLog);
            foreach ([$script, $args, $log] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
