<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\AccountField;
use App\Support\Pfa\Domain;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DomainTest extends TestCase
{
    private const OWNER = 'owner@allowed.test';

    private const OTHER = 'outside@outside.test';

    private const SECRET = "Fixture %'\\ password ";

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-domain-');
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
            'database_tables' => ['domain' => 'managed_domains'],
            'alias_domain' => 'YES',
            'default_aliases' => ['postmaster' => 'local-admin', 'abuse' => 'other@outside.test'],
            'password_expiration' => 'YES',
            'smtp_active_flag' => 'YES',
            'quota' => 'YES',
            'domain_quota' => 'YES',
            'used_quotas' => 'YES',
            'new_quota_table' => 'YES',
            'domain_dns_status_check' => 1,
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
                'password' => 'unused', 'smtp_active' => true, 'quota' => 2097152, 'maildir' => "$domain/$local/",
            ], throw_exceptions: true);
        }
        db_insert('admin', ['username' => 'scoped-admin', 'password' => 'unused'], throw_exceptions: true);
        db_insert('admin', ['username' => 'global-admin', 'password' => 'unused', 'superadmin' => true], throw_exceptions: true);
        db_insert('quota2', ['username' => self::OWNER, 'bytes' => 1048576], [], true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'allowed.test'], ['created'], true);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_legacy_field_builder_and_domain_creation_script_remain_compatible(): void
    {
        global $CONF;
        $path = $this->database.'.hook';
        db_connect()->exec("ALTER TABLE test_managed_domains ADD COLUMN x_backend VARCHAR(255) NOT NULL DEFAULT ''");
        $CONF['domain_struct_hook'] = static function (array $fields): array {
            $fields['x_backend'] = \PFAHandler::pacol(1, 1, 1, 'text', 'domain', '');

            return $fields;
        };
        $CONF['domain_postcreation_script'] = 'printf %s > '.escapeshellarg($path);
        app(PostfixAdmin::class)->labels('en');

        $modern = AccountField::define(1, 1, 0, 'text', 'domain', '', not_in_db: 1, dont_write_to_db: 1);
        self::assertSame($modern, \PFAHandler::pacol(1, 1, 0, 'text', 'domain', '', not_in_db: 1, dont_write_to_db: 1));
        self::assertSame($modern, \App\Support\Pfa\PFAHandler::pacol(1, 1, 0, 'text', 'domain', '', not_in_db: 1, dont_write_to_db: 1));
        self::assertFalse(method_exists(\PFAHandler::class, 'save'));
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        }, E_USER_DEPRECATED);
        try {
            self::assertSame($modern, \PFAHandler::pacol(1, 1, 0, 'text', 'domain', '', '', [], ['not_in_db' => 1, 'dont_write_to_db' => 1]));
        } finally {
            restore_error_handler();
        }
        self::assertSame([[E_USER_DEPRECATED, 'PFAHandler::pacol() - passing mutiopt as an array is deprecated, please use the remaining parameters']], $warnings);

        try {
            $domain = new Domain(1, 'global-admin');
            self::assertTrue($domain->init('hook.example.test'));
            self::assertTrue($domain->set(['x_backend' => 'fixture', 'default_aliases' => '0']));
            self::assertTrue($domain->save());
            self::assertSame('hook.example.test', file_get_contents($path));
            self::assertSame('fixture', db_query_one('SELECT x_backend FROM test_managed_domains WHERE domain = ?', ['hook.example.test'])['x_backend']);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_explicit_creation_commits_default_aliases_before_invoking_the_script(): void
    {
        global $CONF;
        $source = <<<'HOOK'
            $db = new PDO('sqlite:'.$argv[1]);
            $query = $db->prepare('SELECT count(*) FROM test_alias WHERE domain = ?');
            $query->execute([$argv[3]]);
            file_put_contents($argv[2], $argv[3].':'.$query->fetchColumn());
            HOOK;
        $capture = $this->database.'.explicit-hook';
        $CONF['domain_postcreation_script'] = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($source)
            .' -- '.escapeshellarg($this->database).' '.escapeshellarg($capture);
        $CONF['domain_postedit_script'] = $CONF['domain_postcreation_script'];
        $CONF['domain_postdeletion_script'] = $CONF['domain_postcreation_script'];
        app(PostfixAdmin::class)->labels('en');
        $operation = new Domain(1, 'global-admin');
        $name = 'explicit.example.test';
        try {
            db_connect()->exec("CREATE TRIGGER reject_default_alias BEFORE INSERT ON test_alias BEGIN SELECT RAISE(ABORT, 'fixture'); END");
            $failed = $operation->create($name, ['default_aliases' => '1']);
            self::assertFalse($failed['saved']);
            self::assertFileDoesNotExist($capture);
            self::assertNull(db_query_one('SELECT domain FROM test_managed_domains WHERE domain = ?', [$name]));
            db_connect()->exec('DROP TRIGGER reject_default_alias');

            $created = $operation->create(strtoupper($name), ['default_aliases' => '1']);
            self::assertTrue($created['saved']);
            self::assertSame([], $created['errors']);
            self::assertSame($name.':2', file_get_contents($capture));
            self::assertFalse($operation->create($name, [])['saved']);
            self::assertFalse((new Domain(1, 'scoped-admin'))->create('denied.example.test', [])['saved']);
            unlink($capture);
            $editor = new Domain(0, 'global-admin');
            self::assertTrue($editor->update($name, ['description' => 'Saved'])['saved']);
            self::assertSame($name.':2', file_get_contents($capture));
            self::assertTrue($editor->remove($name)['saved']);
            self::assertSame($name.':0', file_get_contents($capture));
        } finally {
            if (is_file($capture)) {
                unlink($capture);
            }
        }
    }

    public function test_shared_domain_operations_preserve_limits_scope_and_atomic_deletion(): void
    {
        $global = new Domain(1, 'global-admin');
        self::assertFalse((new Domain(1, 'scoped-admin'))->init('unauthorized.test'));
        self::assertFalse($global->init('ALL'));
        self::assertTrue($global->init('New.Example.Test'));
        self::assertFalse($global->set(['password_expiry' => '-1']));
        self::assertArrayHasKey('password_expiry', $global->errormsg);
        self::assertTrue($global->init('New.Example.Test'));
        self::assertTrue($global->set(['password_expiry' => '30', 'aliases' => '6', 'mailboxes' => '5', 'default_aliases' => '1']), implode(' ', $global->errormsg));
        self::assertTrue($global->save(), implode(' ', $global->errormsg));
        $domain = 'new.example.test';
        $rows = db_query_all('SELECT goto FROM test_alias WHERE domain = ? ORDER BY address', [$domain]);
        self::assertSame(['other@outside.test', 'local-admin@new.example.test'], array_column($rows, 'goto'));

        $scoped = new Domain(0, 'scoped-admin');
        $rows = $scoped->search();
        self::assertSame(['allowed.test'], array_keys($rows));
        self::assertEquals(1, $rows['allowed.test']['smtp_status']);
        self::assertEquals(1, $rows['allowed.test']['total_quota_used']);
        self::assertNull($scoped->find('outside.test'));
        self::assertSame('allowed.test', $scoped->find('ALLOWED.TEST')['domain']);
        self::assertSame([], $scoped->result());
        self::assertTrue($scoped->init('allowed.test'));
        self::assertFalse($scoped->set(['description' => 'no access']));
        self::assertFalse($scoped->delete());
        $scoped->updateDnsStatus('allowed.test', false);
        self::assertSame(0, $scoped->dnsStatus('allowed.test')['dns_active']);
        self::assertSame(1, $scoped->countInactiveDns());
        self::assertNotSame('', $scoped->oldestDnsCheck());
        self::assertSame(1, $scoped->updateMailboxSmtp('allowed.test', false));
        self::assertSame(0, $scoped->updateMailboxSmtp('allowed.test', false));

        $edit = new Domain(0, 'global-admin');
        self::assertTrue($edit->init($domain));
        self::assertTrue($edit->update($domain, ['description' => 'Edited domain'])['saved']);
        db_insert('alias_domain', ['alias_domain' => 'outside.test', 'target_domain' => $domain], throw_exceptions: true);
        self::assertTrue($edit->init($domain));
        self::assertFalse($edit->remove($domain)['saved']);
        self::assertNotEmpty($edit->remove($domain)['errors']);
        self::assertCount(2, db_query_all('SELECT address FROM test_alias WHERE domain = ?', [$domain]));
        db_delete('alias_domain', 'alias_domain', 'outside.test');

        db_connect()->exec("CREATE TRIGGER reject_domain_delete BEFORE DELETE ON test_managed_domains BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertTrue($edit->init($domain));
        self::assertFalse($edit->remove($domain)['saved']);
        self::assertCount(2, db_query_all('SELECT address FROM test_alias WHERE domain = ?', [$domain]));
        db_connect()->exec('DROP TRIGGER reject_domain_delete');

        self::assertTrue($edit->init($domain));
        self::assertTrue($edit->remove($domain)['saved']);
        self::assertFalse($edit->init($domain));
        self::assertSame([], db_query_all('SELECT address FROM test_alias WHERE domain = ?', [$domain]));
    }

    public function test_domain_web_list_and_export_share_scope_and_filters_in_both_modes(): void
    {
        global $CONF;
        $list = '/list.php?table=domain';
        $this->withSession(['pfa.admin.username' => 'scoped-admin', 'pfa.virtual.domain' => 'outside.test', 'pfa.language' => 'en']);
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($list)->assertOk()->assertSee('allowed.test')->assertDontSee('outside.test');
            $csv = $this->get($list.'&output=csv')->assertOk()->streamedContent();
            self::assertStringContainsString('allowed.test', $csv);
            self::assertStringNotContainsString('outside.test', $csv);
        }
        $this->post('/domain-smtp.php', ['domain' => 'outside.test', 'enabled' => '0'])->assertForbidden();
        $this->post('/domain-smtp.php', ['domain' => 'allowed.test', 'enabled' => '0'])->assertRedirect($list);
        $this->withSession(['pfa.admin.username' => 'global-admin']);
        $this->get('/edit.php?table=domain')->assertOk()->assertSee('value[domain]', false);
        $this->get('/edit.php?table=domain&edit=allowed.test')->assertOk()->assertSee('value[password_expiry]', false);
        $this->post('/edit.php?table=domain', ['value' => ['domain' => 'web-created.example.test', 'default_aliases' => '0']])
            ->assertRedirect($list)->assertSessionHas('pfa.admin_messages.success');
        self::assertNotNull(db_query_one('SELECT domain FROM test_managed_domains WHERE domain = ?', ['web-created.example.test']));
        $this->post('/edit.php?table=domain&edit=allowed.test', ['value' => ['description' => 'Web edit']])->assertRedirect($list);
        self::assertSame('Web edit', db_query_one('SELECT description FROM test_managed_domains WHERE domain = ?', ['allowed.test'])['description']);
    }
}
