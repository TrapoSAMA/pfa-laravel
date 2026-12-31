<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\AccountField;
use App\Support\Pfa\AliasDestinations;
use App\Support\Pfa\Config;
use App\Support\Pfa\Login;
use App\Support\Pfa\Mailbox;
use App\Support\Pfa\RouteIntegrity;
use App\Support\Pfa\Vacation;
use App\Support\PostfixAdmin;
use App\Support\PostfixAdminDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Tester\CommandTester;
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
        ]);
        $driver = getenv('PFA_TEST_DATABASE');
        if ($driver !== false) {
            self::assertContains($driver, ['mysqli', 'pgsql']);
            $CONF = array_replace($CONF, [
                'database_type' => $driver,
                'database_host' => '127.0.0.1',
                'database_name' => 'postfixadmin',
                'database_user' => 'postfixadmin',
                'database_password' => 'fixture-password',
            ]);
        }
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
            $this->seedAlias(['address' => $mailbox, 'domain' => $domain, 'goto' => $mailbox]);
        }
        db_insert('admin', ['username' => 'scoped-admin', 'password' => 'unused'], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'allowed.test'], ['created'], true);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            foreach ([$this->database, $this->database.'.hook', $this->database.'.args.2', $this->database.'.args.4', $this->database.'.stdin'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
        parent::tearDown();
    }

    public function test_mailbox_cleanup_web_selects_only_visible_routes_and_rejects_stale_reviews(): void
    {
        foreach (['a@allowed.test', 'b@allowed.test', 'hidden@outside.test'] as $source) {
            $this->seedAlias(['address' => $source, 'domain' => explode('@', $source)[1], 'goto' => self::OWNER]);
        }
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $request = ['table' => 'mailbox', 'delete' => self::OWNER];
        $page = $this->post('/delete.php', $request)->assertOk()->assertSee('a@allowed.test')
            ->assertDontSee('hidden@outside.test')->assertSee('data-select-routes', false);
        $revision = $page->viewData('preview')['revision'];
        $store = new AliasDestinations(new PostfixAdminDatabase);
        $store->setTarget('a@allowed.test', self::OTHER, true);
        $this->post('/delete.php', $request + ['revision' => $revision, 'confirmed' => '1'])->assertStatus(409);
        $current = $this->post('/delete.php', $request)->assertOk()->viewData('preview');
        $this->post('/delete.php', $request + ['revision' => $current['revision'], 'confirmed' => '1',
            'selected' => ['a@allowed.test']])->assertRedirect();
        self::assertSame([self::OTHER], $store->forAddress('a@allowed.test'));
        self::assertSame([self::OWNER], $store->forAddress('b@allowed.test'));
        self::assertSame([self::OWNER], $store->forAddress('hidden@outside.test'));
        self::assertNull((new Mailbox(0, 'scoped-admin'))->find(self::OWNER));
    }

    public function test_mailbox_cleanup_cli_interactive_retention_and_cancellation(): void
    {
        $this->seedAlias(['address' => 'a@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER]);
        $command = new CommandTester(Artisan::all()['pfa:manage']);
        $arguments = ['module' => 'mailbox', 'task' => 'delete', 'arguments' => [self::OWNER]];
        $command->setInputs(['q']);
        self::assertSame(0, $command->execute($arguments));
        self::assertStringContainsString('[x] a@allowed.test', $command->getDisplay());
        self::assertNotNull((new Mailbox)->find(self::OWNER));
        $command->setInputs(['1', 'c', 'yes']);
        self::assertSame(0, $command->execute($arguments));
        self::assertNull((new Mailbox)->find(self::OWNER));
        self::assertSame([self::OWNER], (new AliasDestinations(new PostfixAdminDatabase))->forAddress('a@allowed.test'));
    }

    public function test_mailbox_cleanup_cli_defaults_and_exclusions(): void
    {
        foreach (['a', 'b'] as $name) {
            $this->seedAlias(['address' => $name.'@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER]);
        }
        $this->artisan('pfa:manage', ['module' => 'mailbox', 'task' => 'delete',
            'arguments' => [self::OWNER, 'keep=b@allowed.test'], '--no-interaction' => true])->assertSuccessful();
        $store = new AliasDestinations(new PostfixAdminDatabase);
        self::assertSame([], $store->forAddress('a@allowed.test'));
        self::assertSame([self::OWNER], $store->forAddress('b@allowed.test'));
    }

    public function test_mailbox_cleanup_restores_exclusive_forward_and_rolls_back_on_mailbox_failure(): void
    {
        $this->repairFixture();
        $store = new AliasDestinations(new PostfixAdminDatabase);
        $store->sync(self::OTHER, [self::OWNER], [self::OTHER]);
        $handler = new Mailbox(0, 'repair-admin');
        if (getenv('PFA_TEST_DATABASE') === false) {
            db_connect()->exec("CREATE TRIGGER deny_cleanup BEFORE DELETE ON test_managed_mailboxes BEGIN SELECT RAISE(ABORT, 'fixture'); END");
            self::assertFalse($handler->remove(self::OWNER)['saved']);
            self::assertSame([self::OWNER], $store->forAddress(self::OTHER));
            self::assertSame(0, (int) db_connect()->query('SELECT COUNT(*) FROM test_log')->fetchColumn());
            db_connect()->exec('DROP TRIGGER deny_cleanup');
        }
        self::assertTrue($handler->remove(self::OWNER)['saved']);
        self::assertSame([self::OTHER], $store->forAddress(self::OTHER));
        self::assertNotNull($handler->find(self::OTHER));
    }

    public function test_global_repair_is_restricted_to_active_superadmins(): void
    {
        $this->repairFixture();
        $this->get('/route-repair.php')->assertRedirectToRoute('postfixadmin.admin.login');
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $this->get('/list.php?table=domain')->assertOk()->assertDontSee('route-repair.php');
        $this->get('/route-repair.php')->assertForbidden();
        $this->post('/route-repair.php', ['operation' => 'all'])->assertForbidden();
    }

    public function test_global_repair_previews_partial_selection_then_repairs_remaining_routes(): void
    {
        $engine = $this->repairFixture();
        $this->withPortalSession(['pfa.admin.username' => 'repair-admin', 'pfa.language' => 'en']);
        $store = new AliasDestinations(new PostfixAdminDatabase);
        $store->setTarget('a@allowed.test', 'second@allowed.test', true);
        $url = '/route-repair.php';
        $scan = $this->get($url)->assertOk()->assertSee('Alias and forwarding repair')->assertSee('gone@outside.test');
        $preview = $this->post($url, ['operation' => 'preview', 'selected' => ['0'], 'revision' => $scan->viewData('revision')])
            ->assertOk()->assertSee('Remove destination')->assertDontSee('b@allowed.test');
        self::assertCount(2, $store->forAddress('a@allowed.test'));
        $apply = ['operation' => 'apply', 'confirmation' => $preview->viewData('confirmation')];
        $this->post($url, $apply)->assertRedirect()->assertSessionHas('pfa.admin_messages');
        self::assertSame(['second@allowed.test'], $store->forAddress('a@allowed.test'));
        $this->post($url, $apply)->assertRedirect()->assertSessionHas('pfa.admin_errors');
        $scan = $this->get($url)->assertOk();
        $all = $this->post($url, ['operation' => 'all', 'revision' => $scan->viewData('revision')])->assertOk();
        self::assertCount(2, $all->viewData('routes'));
        $this->post($url, ['operation' => 'apply', 'confirmation' => $all->viewData('confirmation')])
            ->assertRedirect()->assertSessionHas('pfa.admin_messages');
        self::assertSame([], $engine->globalScan('repair-admin')['routes']);
        $this->get($url)->assertOk()->assertDontSee('name="operation"', false);
    }

    public function test_global_repair_skips_manual_cases_and_rejects_stale_confirmation(): void
    {
        $this->repairFixture();
        $this->withPortalSession(['pfa.admin.username' => 'repair-admin', 'pfa.language' => 'en']);
        $store = new AliasDestinations(new PostfixAdminDatabase);
        $store->setTarget('b@allowed.test', Vacation::aliasTarget('b@allowed.test'), true);
        $url = '/route-repair.php';
        $scan = $this->get($url)->assertOk()->assertSee('Keep');
        $request = ['operation' => 'all', 'revision' => $scan->viewData('revision')];
        $all = $this->post($url, $request)->assertOk();
        self::assertSame(['a@allowed.test'], array_keys($all->viewData('routes')));
        $this->seedAlias(['address' => 'gone@outside.test', 'domain' => 'outside.test', 'goto' => self::OTHER]);
        $this->post($url, ['operation' => 'apply', 'confirmation' => $all->viewData('confirmation')])
            ->assertRedirect()->assertSessionHas('pfa.admin_errors');
        $this->post($url, $request)->assertRedirect()->assertSessionHas('pfa.admin_errors');
        self::assertSame(['gone@outside.test'], $store->forAddress('a@allowed.test'));
    }

    public function test_global_scan_batches_queries_for_ordinary_aliases(): void
    {
        $this->repairFixture();
        $database = new PostfixAdminDatabase;
        $connection = $database->connection();
        $engine = new RouteIntegrity($database);
        $connection->enableQueryLog();
        $engine->globalScan('repair-admin');
        $baseline = count($connection->getQueryLog());
        foreach (range(1, 40) as $index) {
            $this->seedAlias(['address' => "team$index@allowed.test", 'domain' => 'allowed.test', 'goto' => "gone$index@outside.test"]);
        }
        $connection->flushQueryLog();
        self::assertCount(42, $engine->globalScan('repair-admin')['routes']);
        self::assertLessThanOrEqual($baseline + 1, count($connection->getQueryLog()));
    }

    private function repairFixture(): RouteIntegrity
    {
        global $CONF;
        $CONF['alias_control'] = 'YES';
        $CONF['alias_control_admin'] = 'YES';
        app(PostfixAdmin::class)->labels('en');
        db_insert('admin', ['username' => 'repair-admin', 'password' => 'unused', 'superadmin' => 1], throw_exceptions: true);
        foreach (['a', 'b'] as $source) {
            $this->seedAlias(['address' => $source.'@allowed.test', 'domain' => 'allowed.test', 'goto' => 'gone@outside.test']);
        }

        return new RouteIntegrity;
    }

    public function test_route_repair_preserves_lists_vacation_and_upstream_aliases(): void
    {
        $engine = $this->repairFixture();
        $missing = 'gone@outside.test';
        $this->seedAlias(['address' => 'chain@allowed.test', 'domain' => 'allowed.test', 'goto' => 'a@allowed.test']);
        $this->seedAlias(['address' => 'list@allowed.test', 'domain' => 'allowed.test', 'active' => 0,
            'goto' => $missing.',second@outside.test,'.self::OTHER]);
        $store = new AliasDestinations(new PostfixAdminDatabase);
        $vacation = Vacation::aliasTarget(self::OWNER);
        $store->sync(self::OWNER, [$missing, $vacation], [self::OWNER]);
        $store->setTarget(self::OTHER, $missing, true);
        $review = $engine->reviewRepair('repair-admin', [
            'a@allowed.test' => [$missing], 'list@allowed.test' => [$missing, 'second@outside.test'],
            self::OWNER => [$missing], self::OTHER => [$missing],
        ]);
        $actions = $engine->repair('repair-admin', $review);
        self::assertSame('restore_local_delivery', $actions[self::OWNER]);
        self::assertSame('delete_alias', $actions['a@allowed.test']);
        self::assertSame('remove_destination', $actions[self::OTHER]);
        self::assertEqualsCanonicalizing([self::OWNER, $vacation], $store->forAddress(self::OWNER));
        self::assertSame([self::OTHER], $store->forAddress(self::OTHER));
        self::assertSame([self::OTHER], $store->forAddress('list@allowed.test'));
        self::assertSame([], $store->forAddress('a@allowed.test'));
        self::assertSame(['a@allowed.test'], $store->forAddress('chain@allowed.test'));
        self::assertSame(2, (int) db_connect()->query('SELECT COUNT(*) FROM test_managed_mailboxes')->fetchColumn());
        self::assertSame(4, (int) db_connect()->query('SELECT COUNT(*) FROM test_log')->fetchColumn());
        self::assertSame(0, (int) db_connect()->query("SELECT COUNT(*) FROM test_alias_base WHERE address='list@allowed.test' AND active")->fetchColumn());
        self::assertSame(['allowed.test' => 2], $engine->findings('repair-admin', ['allowed.test'])['counts']);
    }

    public function test_route_repair_rejects_revoked_forged_changed_and_recreated_routes(): void
    {
        $engine = $this->repairFixture();
        $source = 'a@allowed.test';
        $missing = 'gone@outside.test';
        $selection = [$source => [$missing]];
        $review = $engine->reviewRepair('repair-admin', $selection);
        $forged = $review;
        $forged[$source]['plan']['action'] = 'remove_destination';
        $store = new AliasDestinations(new PostfixAdminDatabase);
        foreach (['restricted', 'forged', 'changed', 'recreated', 'revoked'] as $scenario) {
            if ($scenario === 'changed') {
                $store->setTarget($source, self::OWNER, true);
            } elseif ($scenario === 'recreated') {
                $store->setTarget($source, self::OWNER, false);
                $this->seedAlias(['address' => $missing, 'domain' => 'outside.test', 'goto' => self::OTHER]);
            } elseif ($scenario === 'revoked') {
                db_connect()->exec("UPDATE test_admin SET superadmin = FALSE WHERE username = 'repair-admin'");
            }
            try {
                $engine->repair($scenario === 'restricted' ? 'scoped-admin' : 'repair-admin', $scenario === 'forged' ? $forged : $review);
                self::fail($scenario);
            } catch (\DomainException) {
                self::assertContains($missing, $store->forAddress($source));
            }
        }
        self::assertSame(0, (int) db_connect()->query('SELECT COUNT(*) FROM test_log')->fetchColumn());
    }

    public function test_route_repair_rejects_changed_recipients_even_when_action_is_unchanged(): void
    {
        $engine = $this->repairFixture();
        $source = 'a@allowed.test';
        $store = new AliasDestinations(new PostfixAdminDatabase);
        $store->setTarget($source, self::OWNER, true);
        $review = $engine->reviewRepair('repair-admin', [$source => ['gone@outside.test']]);
        $store->setTarget($source, self::OTHER, true);
        $this->expectException(\DomainException::class);
        $engine->repair('repair-admin', $review);
    }

    public function test_route_repair_cannot_commit_without_enabled_audit(): void
    {
        if (getenv('PFA_TEST_DATABASE') !== false) {
            self::markTestSkipped('SQLite failure injection.');
        }
        $engine = $this->repairFixture();
        $selection = ['a@allowed.test' => ['gone@outside.test']];
        $review = $engine->reviewRepair('repair-admin', $selection);
        db_connect()->exec('CREATE TRIGGER deny_log BEFORE INSERT ON test_log BEGIN SELECT RAISE(IGNORE); END');
        try {
            $engine->repair('repair-admin', $review);
            self::fail('Expected audit failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('Unable to record route changes.', $error->getMessage());
        }
        self::assertSame($review, $engine->reviewRepair('repair-admin', $selection));
    }

    public function test_route_repair_rolls_back_previous_changes_and_audit_on_failure(): void
    {
        if (getenv('PFA_TEST_DATABASE') !== false) {
            self::markTestSkipped('SQLite failure injection.');
        }
        $engine = $this->repairFixture();
        $selection = ['a@allowed.test' => ['gone@outside.test'], 'b@allowed.test' => ['gone@outside.test']];
        $review = $engine->reviewRepair('repair-admin', $selection);
        db_connect()->exec("CREATE TRIGGER deny_repair BEFORE DELETE ON test_alias_base WHEN OLD.address='b@allowed.test' BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        try {
            $engine->repair('repair-admin', $review);
            self::fail('Expected the second source to fail.');
        } catch (\RuntimeException $error) {
            self::assertSame('Unable to apply route repair.', $error->getMessage());
        }
        self::assertSame($review, $engine->reviewRepair('repair-admin', $selection));
        self::assertSame(0, (int) db_connect()->query('SELECT COUNT(*) FROM test_log')->fetchColumn());
    }

    public function test_live_route_warnings_follow_source_permissions_and_disappear_after_correction(): void
    {
        global $CONF;
        $CONF['alias_control_admin'] = 'YES';
        $CONF['alias_control'] = 'YES';
        $CONF['recipient_delimiter'] = '+';
        app(PostfixAdmin::class)->labels('en');
        db_insert('admin', ['username' => 'global-admin', 'password' => 'unused', 'superadmin' => 1], throw_exceptions: true);
        $list = 'list@allowed.test';
        $missing = 'old@outside.test';
        $this->seedAlias(['address' => $list, 'domain' => 'allowed.test', 'goto' => implode(',', [
            $missing, self::OTHER, 'owner+tag@allowed.test', 'remote@external.test', Vacation::aliasTarget($list),
        ])]);
        $this->seedAlias(['address' => '@outside.test', 'domain' => 'outside.test', 'goto' => 'unknown@allowed.test']);
        db_insert('alias_destination', ['address' => self::OWNER, 'destination' => $missing], [], true);
        $scan = new RouteIntegrity;
        $domains = ['allowed.test', 'outside.test'];
        $sources = [$list, self::OWNER, '@outside.test'];
        $visible = $scan->findings('scoped-admin', $domains, $sources);
        self::assertSame(['allowed.test' => 2], $visible['counts']);
        self::assertEquals([$list => [$missing => true], self::OWNER => [$missing => true]], $visible['missing']);
        self::assertSame([], $scan->findings('scoped-admin', $domains)['missing']);
        self::assertEquals(['allowed.test' => 2, 'outside.test' => 1], $scan->findings('global-admin', $domains)['counts']);
        self::assertSame([], $scan->findings('unknown', $domains)['counts']);

        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $this->get('/list.php?table=domain')->assertOk()->assertSee('Missing local destinations (2)')->assertDontSee($missing);
        $url = '/list-virtual.php?domain=allowed.test&tab=all';
        $html = $this->get($url)->assertOk()->getContent();
        self::assertSame(4, substr_count($html, 'popovertarget="route-warning-'));
        $this->seedAlias(['address' => $missing, 'domain' => 'outside.test', 'goto' => self::OTHER]);
        self::assertSame([], $scan->findings('scoped-admin', $domains)['counts']);
        $this->get($url)->assertOk()->assertDontSee('route-warning-');
    }

    public function test_route_warnings_skip_secondary_mx_domain_aliases_and_hidden_forwarding(): void
    {
        global $CONF;
        $CONF['alias_control_admin'] = 'NO';
        app(PostfixAdmin::class)->labels('en');
        db_insert('domain', ['domain' => 'relay.test', 'description' => '', 'transport' => 'virtual', 'backupmx' => 1], throw_exceptions: true);
        db_insert('alias_domain', ['alias_domain' => 'outside.test', 'target_domain' => 'allowed.test'], throw_exceptions: true);
        db_insert('alias_destination', ['address' => self::OWNER, 'destination' => 'missing@allowed.test'], [], true);
        $this->seedAlias(['address' => 'list@allowed.test', 'domain' => 'allowed.test',
            'goto' => 'absent@relay.test,absent@outside.test']);
        self::assertSame([], (new RouteIntegrity)->findings('scoped-admin', ['allowed.test'])['counts']);
    }

    public function test_route_counts_span_multiple_batches_and_include_inactive_sources(): void
    {
        $targets = array_map(fn ($i) => "missing$i@allowed.test", range(1, 351));
        $this->seedAlias(['address' => 'list@allowed.test', 'domain' => 'allowed.test',
            'active' => 0, 'goto' => implode(',', $targets)]);
        self::assertSame(['allowed.test' => 351], (new RouteIntegrity)->findings('scoped-admin', ['allowed.test'])['counts']);
    }

    public function test_removal_preview_respects_field_hooks_and_excludes_indirect_sources(): void
    {
        global $CONF;
        $CONF['alias_struct_hook'] = static function (array $fields): array {
            $fields['goto']['editable'] = 0;

            return $fields;
        };
        app(PostfixAdmin::class)->labels('en');
        $list = 'list@allowed.test';
        $this->seedAlias(['address' => $list, 'domain' => 'allowed.test', 'goto' => self::OWNER.',other@remote.test']);
        $this->seedAlias(['address' => 'chain@allowed.test', 'domain' => 'allowed.test', 'goto' => $list]);
        $admin = new Mailbox(0, 'scoped-admin');
        $routes = $admin->removalDependencies(strtoupper(self::OWNER));
        self::assertSame([$list], array_keys($routes));
        self::assertSame('review', $routes[$list]['action']);
        self::assertFalse($routes[$list]['permitted']);
        self::assertNull($admin->removalDependencies('missing@allowed.test'));
        self::assertNull((new Mailbox(0, self::OWNER, 0))->removalDependencies(self::OWNER));
    }

    public function test_removal_dependencies_recheck_permissions_and_separate_vacation(): void
    {
        global $CONF;
        $CONF['alias_control_admin'] = 'YES';
        $CONF['special_alias_control'] = 'NO';
        $CONF['default_aliases'] = ['postmaster' => 'root'];
        app(PostfixAdmin::class)->labels('en');
        $this->seedAlias(['address' => 'postmaster@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER]);
        $source = 'forward@allowed.test';
        db_insert('mailbox', ['username' => $source, 'local_part' => 'forward', 'domain' => 'allowed.test',
            'password' => 'unused', 'maildir' => 'allowed.test/forward/', 'name' => 'forward'], throw_exceptions: true);
        $this->seedAlias(['address' => $source, 'domain' => 'allowed.test',
            'goto' => self::OWNER.','.Vacation::aliasTarget($source)]);
        $admin = new Mailbox(0, 'scoped-admin');
        $routes = $admin->removalDependencies(self::OWNER);
        self::assertFalse($routes['postmaster@allowed.test']['permitted']);
        self::assertTrue($routes[$source]['vacation']);
        self::assertFalse($routes[$source]['local_copy']);
        self::assertTrue($routes[$source]['last_destination']);
        self::assertTrue($routes[$source]['permitted']);
        self::assertSame('restore_local_delivery', $routes[$source]['action']);
        self::assertSame('review', $routes['postmaster@allowed.test']['action']);
        db_connect()->exec("UPDATE test_domain_admins SET active = FALSE WHERE username = 'scoped-admin'");
        self::assertNull($admin->removalDependencies(self::OWNER));
    }

    public function test_removal_dependencies_are_direct_scoped_and_read_only(): void
    {
        global $CONF;
        $CONF['alias_control'] = 'YES';
        app(PostfixAdmin::class)->labels('en');
        db_insert('admin', ['username' => 'global-admin', 'password' => 'unused', 'superadmin' => 1], throw_exceptions: true);
        $this->seedAlias(['address' => 'list@allowed.test', 'domain' => 'allowed.test',
            'active' => 0, 'goto' => self::OWNER.',private@remote.test']);
        $this->seedAlias(['address' => '@outside.test', 'domain' => 'outside.test', 'goto' => self::OWNER]);
        $this->seedAlias(['address' => 'near@allowed.test', 'domain' => 'allowed.test', 'goto' => 'x'.self::OWNER]);
        db_insert('alias_destination', ['address' => self::OTHER, 'destination' => self::OWNER], [], true);

        $admin = new Mailbox(0, 'scoped-admin');
        self::assertNull($admin->removalDependencies(self::OTHER));
        $visible = $admin->removalDependencies(self::OWNER);
        self::assertSame(['list@allowed.test'], array_keys($visible));
        self::assertFalse($visible['list@allowed.test']['active']);
        self::assertFalse($visible['list@allowed.test']['last_destination']);
        self::assertStringNotContainsString('private', serialize($visible));

        $all = (new Mailbox(0, 'global-admin'))->removalDependencies(self::OWNER);
        self::assertCount(3, $all);
        self::assertSame('delete_alias', $all['@outside.test']['action']);
        self::assertSame('remove_destination', $all[self::OTHER]['action']);
        self::assertSame('remove_destination', $visible['list@allowed.test']['action']);
        self::assertTrue($all['@outside.test']['last_destination']);
        self::assertTrue($all[self::OTHER]['forwarding']);
        self::assertTrue($all[self::OTHER]['local_copy']);
        self::assertSame($visible, $admin->removalDependencies(self::OWNER));
    }

    public function test_forwarding_search_and_csv_keep_one_row_per_mailbox(): void
    {
        global $CONF;
        $CONF['alias_control_admin'] = 'YES';
        app(PostfixAdmin::class)->labels('en');
        $address = db_connect()->query("SELECT address FROM test_alias_base WHERE domain='allowed.test' LIMIT 1")->fetchColumn();
        foreach (['one@remote.test', 'two@remote.test'] as $target) {
            db_insert('alias_destination', ['address' => $address, 'destination' => $target], [], true);
        }
        $mailboxes = new Mailbox(0, 'scoped-admin');
        [$export] = $mailboxes->overview(['allowed.test'], 'allowed.test', ['_' => 'remote.test'], null, 0, null);
        self::assertCount(1, $export);
        self::assertEqualsCanonicalizing([$address, 'one@remote.test', 'two@remote.test'], explode(',', $export[0]['goto']));
        [$page] = $mailboxes->overview(['allowed.test'], 'allowed.test', ['_' => 'remote.test'], 10, 0, null);
        self::assertCount(1, $page);
        self::assertSame(['one@remote.test', 'two@remote.test'], $page[0]['goto_other']);
    }

    public function test_mailbox_password_changes_require_current_password_and_apply_policy(): void
    {
        global $CONF;
        $CONF['min_password_length'] = 12;
        $original = 'Original fixture password';
        $replacement = 'Replacement fixture password 42';
        $login = new Login('mailbox');

        self::assertTrue($login->login(self::OWNER, $original));
        try {
            $login->changePassword(self::OWNER, $replacement, 'wrong');
            self::fail('Incorrect current password accepted');
        } catch (\Exception $error) {
            self::assertSame(Config::lang('pPassword_password_current_text_error'), $error->getMessage());
        }
        try {
            $login->changePassword(self::OWNER, 'short', $original);
            self::fail('Short password accepted');
        } catch (\InvalidArgumentException $error) {
            self::assertNotEmpty($error->getMessage());
        }
        self::assertTrue(app(PostfixAdmin::class)->asActor(
            self::OWNER, ['user'], fn (): bool => $login->changePassword(self::OWNER, $replacement, $original),
        ));
        self::assertTrue($login->login(self::OWNER, $replacement));
    }

    public function test_mailbox_and_alias_writes_roll_back_together_and_keep_limits(): void
    {
        global $CONF;
        $username = 'new@allowed.test';
        $password = 'Synthetic fixture password123!';
        $input = ['password' => $password, 'password2' => $password, 'name' => 'New mailbox', 'quota' => 24, 'welcome_mail' => 0, 'x_backend' => 'fixture'];
        db_connect()->exec("ALTER TABLE test_managed_mailboxes ADD COLUMN x_backend VARCHAR(255) NOT NULL DEFAULT ''");
        $CONF['mailbox_struct_hook'] = static function (array $fields): array {
            $fields['x_backend'] = AccountField::define(1, 1, 1, 'text', 'mailbox', '');

            return $fields;
        };
        $called = [];
        $CONF['mailbox_postcreation_hook'] = static function (string $name, array $values) use (&$called): void {
            $called = [$name, $values['quota'], $values['maildir'], $values['x_backend']];
        };
        app(PostfixAdmin::class)->labels('en');
        $script = $this->database.'.hook';
        file_put_contents($script, 'printf "%s\n" "$@" > '.escapeshellarg($this->database.'.args').'".$#"'."\n"
            .'cat > '.escapeshellarg($this->database.'.stdin')."\n");
        Config::write('mailbox_postcreation_script', '/bin/sh '.escapeshellarg($script));
        Config::write('mailbox_postpassword_script', '/bin/sh '.escapeshellarg($script));
        $create = new Mailbox(1, 'scoped-admin');
        self::assertFalse($create->create('new@outside.test', $input)['saved']);
        $invalid = $create->create($username, ['quota' => 51] + $input);
        self::assertFalse($invalid['saved']);
        self::assertArrayHasKey('quota', $invalid['errors']);

        db_connect()->exec("CREATE TRIGGER reject_mailbox BEFORE INSERT ON test_managed_mailboxes BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertFalse($create->create($username, $input)['saved']);
        self::assertNull(db_query_one('SELECT address FROM test_alias WHERE address = ?', [$username]));
        self::assertSame([], $called);
        self::assertFileDoesNotExist($this->database.'.args.2');
        self::assertFileDoesNotExist($this->database.'.args.4');
        db_connect()->exec('DROP TRIGGER reject_mailbox');

        $created = $create->create(strtoupper($username), $input);
        self::assertTrue($created['saved'], implode(' ', $created['errors']));
        self::assertSame([], $created['errors']);
        self::assertSame([$username, 'allowed.test'], file($this->database.'.args.2', FILE_IGNORE_NEW_LINES));
        self::assertSame("\0".$password."\0", file_get_contents($this->database.'.stdin'));
        self::assertSame($username, db_query_one('SELECT goto FROM test_alias WHERE address = ?', [$username])['goto']);
        $read = new Mailbox(0, 'scoped-admin');
        $record = $read->find($username);
        self::assertEquals(24, $record['quota']);
        self::assertSame([$username, 'allowed.test', $record['maildir'], (string) (24 * 1048576)], file($this->database.'.args.4', FILE_IGNORE_NEW_LINES));
        self::assertSame([$username, 24 * 1048576, $record['maildir'], 'fixture'], $called);
        self::assertTrue((new Login('mailbox'))->login($username, $password));
        self::assertArrayNotHasKey('password', $record);
        self::assertFalse($read->update(self::OTHER, ['active' => false])['saved']);
        self::assertFalse($read->remove(self::OTHER)['saved']);

        db_connect()->exec("CREATE TRIGGER reject_mailbox_update BEFORE UPDATE ON test_managed_mailboxes BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertFalse($read->update($username, ['active' => false])['saved']);
        self::assertContains(db_query_one('SELECT active FROM test_alias WHERE address = ?', [$username])['active'], [1, '1', true, 't']);
        db_connect()->exec('DROP TRIGGER reject_mailbox_update');
        self::assertTrue($read->update($username, ['active' => false])['saved']);
        self::assertContains(db_query_one('SELECT active FROM test_alias WHERE address = ?', [$username])['active'], [0, '0', false, 'f']);

        db_insert('mailbox_app_password', ['username' => $username, 'description' => 'fixture', 'password_hash' => 'fixture'], [], true);
        db_insert('totp_exception_address', ['username' => $username, 'ip' => '192.0.2.40', 'description' => 'fixture'], throw_exceptions: true);
        db_connect()->exec("CREATE TRIGGER reject_mailbox_delete BEFORE DELETE ON test_managed_mailboxes BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        self::assertFalse($read->remove($username)['saved']);
        self::assertNotNull(db_query_one('SELECT address FROM test_alias WHERE address = ?', [$username]));
        self::assertNotNull(db_query_one('SELECT id FROM test_mailbox_app_password WHERE username = ?', [$username]));
        db_connect()->exec('DROP TRIGGER reject_mailbox_delete');

        Config::write('mailbox_postdeletion_script', '/bin/false');
        $removed = $read->remove($username);
        self::assertTrue($removed['saved']);
        self::assertSame([Config::lang('mailbox_postdel_failed')], $removed['errors']);
        self::assertNull($read->find($username));
        self::assertNull(db_query_one('SELECT address FROM test_alias WHERE address = ?', [$username]));
        self::assertNull(db_query_one('SELECT id FROM test_mailbox_app_password WHERE username = ?', [$username]));
        self::assertNull(db_query_one('SELECT id FROM test_totp_exception_address WHERE username = ?', [$username]));
    }

    public static function mailboxActionColumnCases(): array
    {
        return [
            'domain admin with both actions' => [false, 'NO', 'YES', 'YES', 'YES', true, true],
            'domain admin ignores global alias setting' => [false, 'YES', 'NO', 'YES', 'NO', false, false],
            'global admin uses global alias setting' => [true, 'YES', 'NO', 'NO', 'YES', true, false],
            'global admin ignores domain alias setting' => [true, 'NO', 'YES', 'YES', 'YES', false, true],
        ];
    }

    #[DataProvider('mailboxActionColumnCases')]
    public function test_mailbox_action_headers_match_the_rendered_cells(
        bool $global,
        string $aliasControl,
        string $aliasControlAdmin,
        string $vacation,
        string $vacationControlAdmin,
        bool $expectAlias,
        bool $expectVacation,
    ): void {
        global $CONF;
        $CONF['alias_control'] = $aliasControl;
        $CONF['alias_control_admin'] = $aliasControlAdmin;
        $CONF['vacation'] = $vacation;
        $CONF['vacation_control_admin'] = $vacationControlAdmin;
        if ($global) {
            db_update('admin', 'username', 'scoped-admin', ['superadmin' => true]);
        }

        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $labels = app(PostfixAdmin::class)->labels('en');
        $actions = [
            [route('postfixadmin.admin.vacation', ['username' => self::OWNER]), $expectVacation],
            [route('postfixadmin.admin.edit', ['table' => 'forwarding', 'edit' => self::OWNER]), $expectAlias],
        ];

        $response = $this->get('/list-virtual.php?domain=allowed.test&tab=mailbox')->assertOk();
        $overview = $this->get('/list-virtual.php?domain=allowed.test&tab=all')->assertOk();
        $overview->assertSee('id="overview"', false);
        $response->assertSee('class="card-header d-block p-3"', false);
        $overview->assertSee('aria-labelledby="mailbox-list-heading"', false);
        $overview->assertSee('class="modern-mailbox-status"', false);
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $headers = $xpath->query('//table[@id="mailbox_table"]/thead/tr/th');
        $rows = $xpath->query('//table[@id="mailbox_table"]/tbody/tr');
        self::assertCount(1, $rows);
        $row = $rows->item(0);
        self::assertStringContainsString(self::OWNER, $row->textContent);
        self::assertCount(1, $xpath->query('./th[@scope="row"]', $row));
        $cells = $xpath->query('./th | ./td', $row);
        self::assertCount($headers->length, $cells);

        $actionHeader = $headers->item($headers->length - 1);
        self::assertSame($labels['modern_list_actions'], trim($actionHeader->textContent));
        $actionCell = $cells->item($cells->length - 1);
        $group = $xpath->query('./div[contains(concat(" ", normalize-space(@class), " "), " gap-1 ")]', $actionCell);
        self::assertCount(1, $group);
        $links = $xpath->query('./a', $group->item(0));
        $expectedLinks = [];
        foreach ($actions as [$href, $expected]) {
            if ($expected) {
                $expectedLinks[] = $href;
            }
        }
        $expectedLinks[] = route('postfixadmin.admin.edit', ['table' => 'mailbox', 'edit' => self::OWNER]);

        self::assertSame($expectedLinks, array_map(
            static fn (\DOMElement $link): string => $link->getAttribute('href'),
            iterator_to_array($links),
        ));
        self::assertCount(2, $xpath->query('.//form', $group->item(0)));
    }

    public function test_legacy_sessions_require_sign_in_and_logout_keeps_the_other_portal(): void
    {
        $this->withSession(['pfa.admin' => ['username' => 'scoped-admin', 'credential' => 'old']])
            ->get('/main.php')->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
        $this->get('/login.php')->assertOk();
        $this->post('/login.php', ['fUsername' => self::OTHER, 'fPassword' => 'invalid'])
            ->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => self::OWNER]);
        $this->post('/logout')->assertRedirect('/login.php')->assertSessionMissing('pfa.admin')
            ->assertSessionHas('pfa.mailbox.username', self::OWNER);
        $this->post('/users/logout')->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
    }

    public function test_admin_mfa_deadline_and_secret_changes_require_a_new_login(): void
    {
        $otp = TOTP::create();
        $credentials = ['fUsername' => 'scoped-admin', 'fPassword' => 'Admin fixture password123!'];
        db_update('admin', 'username', 'scoped-admin', [
            'password' => pacrypt($credentials['fPassword']), 'totp_secret' => $otp->getSecret(),
        ]);
        $this->post('/login.php', $credentials)->assertRedirect('/login-mfa.php');
        $state = session('pfa.admin_pending');
        self::assertStringNotContainsString($otp->getSecret(), serialize($state));
        $this->post('/login-mfa.php', ['fTOTP_code' => 'invalid'])->assertRedirect('/login-mfa.php')->assertSessionMissing('pfa.admin');
        $this->get('/login.php')->assertRedirect('/login-mfa.php');
        $this->travel(4)->minutes();
        $this->get('/login-mfa.php')->assertOk();
        $this->travel(1)->minute();
        $this->post('/login-mfa.php', ['fTOTP_code' => $otp->now()])->assertRedirect('/login.php')
            ->assertSessionMissing('pfa.admin_pending')->assertSessionMissing('pfa.admin');

        $this->post('/login.php', $credentials)->assertRedirect('/login-mfa.php');
        $this->post('/login-mfa.php', ['fTOTP_code' => $otp->now()])->assertRedirect('/main.php');
        $this->get('/main.php')->assertOk();
        db_update('admin', 'username', 'scoped-admin', ['totp_secret' => null]);
        $this->get('/main.php')->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
    }

    public function test_mailbox_mfa_expires_independently_of_admin_session(): void
    {
        global $CONF;
        $CONF['portal_mfa_minutes'] = 2;
        $otp = TOTP::create();
        db_update('mailbox', 'username', self::OWNER, ['totp_secret' => $otp->getSecret()]);
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin']);
        $credentials = ['fUsername' => self::OWNER, 'fPassword' => 'Original fixture password'];
        $this->post('/users/login.php', $credentials)->assertRedirect('/users/login-mfa.php');
        $this->travel(2)->minutes();
        $this->get('/users/login-mfa.php')->assertRedirect('/users/login.php')
            ->assertSessionMissing('pfa.mailbox_pending')->assertSessionHas('pfa.admin.username', 'scoped-admin');
        $this->post('/users/login.php', $credentials)->assertRedirect('/users/login-mfa.php');
        db_update('mailbox', 'username', self::OWNER, ['totp_secret' => TOTP::create()->getSecret()]);
        $this->post('/users/login-mfa.php', ['fTOTP_code' => $otp->now()])->assertRedirect('/users/login.php');
    }

    public function test_totp_self_service_requires_current_code_and_ends_session(): void
    {
        $otp = TOTP::create();
        db_update('mailbox', 'username', self::OWNER, ['totp_secret' => $otp->getSecret()]);
        $this->withPortalSession(['pfa.mailbox.username' => self::OWNER]);
        $url = '/users/totp.php';
        $form = ['action' => 'disable', 'fPassword_current' => 'Original fixture password'];
        $this->get($url)->assertOk()->assertSee('fTOTP_current');
        $this->post($url, $form)->assertOk()->assertViewHas('errors', fn ($errors) => count($errors) > 0);
        $this->post($url, $form + ['fTOTP_current' => $otp->now()])
            ->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
        self::assertNull(db_query_one('SELECT totp_secret FROM test_managed_mailboxes WHERE username = ?', [self::OWNER])['totp_secret']);
    }

    public function test_totp_replacement_verifies_both_authenticators_and_limits_retries(): void
    {
        $otp = TOTP::create();
        db_update('mailbox', 'username', self::OWNER, ['totp_secret' => $otp->getSecret()]);
        $this->withPortalSession(['pfa.mailbox.username' => self::OWNER]);
        $url = '/users/totp.php';
        $view = $this->get($url)->assertOk();
        $this->withCookie(session()->getName(), session()->getId());
        $next = TOTP::create($view->viewData('secret'));
        $form = ['action' => 'enable', 'enrollment' => $view->viewData('challenge'), 'fPassword_current' => 'Original fixture password'];
        for ($i = 0; $i < 8; $i++) {
            $this->post($url, $form + ['fTOTP_code' => $next->now(), 'fTOTP_current' => 'bad'])->assertOk();
        }
        $this->post($url, $form)->assertStatus(429);
        $this->travel(61)->seconds();
        $this->post($url, $form + ['fTOTP_code' => 'bad', 'fTOTP_current' => $otp->now()])->assertOk();
        $this->post($url, $form + ['fTOTP_code' => $next->now(), 'fTOTP_current' => $otp->now()])
            ->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
        self::assertSame($next->getSecret(), db_query_one('SELECT totp_secret FROM test_managed_mailboxes WHERE username = ?', [self::OWNER])['totp_secret']);
    }

    public function test_active_sessions_cannot_extend_the_absolute_deadline(): void
    {
        global $CONF;
        $CONF['portal_session_minutes'] = 15;
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => self::OWNER]);
        $this->travel(14)->minutes();
        $this->get('/main.php')->assertOk();
        $this->get('/users/main.php')->assertOk();
        $this->travel(1)->minute();
        $this->get('/main.php')->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
        $this->get('/users/main.php')->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
    }

    public function test_privilege_changes_rotate_or_end_the_admin_session(): void
    {
        db_update('admin', 'username', 'scoped-admin', ['superadmin' => true]);
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin']);
        $before = session()->getId();
        db_update('admin', 'username', 'scoped-admin', ['superadmin' => false]);
        $this->get('/main.php')->assertOk()->assertSessionHas('pfa.admin.was_superadmin', false);
        self::assertNotSame($before, session()->getId());
        db_update('admin', 'username', 'scoped-admin', ['superadmin' => true]);
        $this->get('/list.php?table=admin')->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
    }

    public function test_earlier_mailbox_sessions_require_sign_in_after_password_change(): void
    {
        $original = 'Original fixture password';
        $password = 'Changed fixture password123!';
        $login = ['fUsername' => self::OWNER, 'fPassword' => $original];
        $this->post('/users/login.php', $login)->assertRedirect('/users/main.php');
        $earlier = session('pfa.mailbox');

        $this->post('/users/login.php', $login)->assertRedirect('/users/main.php');
        $this->post('/users/password.php', [
            'fPassword_current' => $original, 'fPassword' => $password, 'fPassword2' => $password,
        ])->assertRedirect('/users/main.php');

        $this->get('/users/main.php')->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
        $this->withSession(['pfa.mailbox' => $earlier])
            ->post('/users/edit.php?table=alias&edit='.self::OWNER)
            ->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
        $this->post('/users/login.php', ['fUsername' => self::OWNER, 'fPassword' => $password])
            ->assertRedirect('/users/main.php');
        $this->get('/users/main.php')->assertOk();
    }

    public function test_admin_session_uses_current_privileges_and_requires_an_active_account(): void
    {
        $username = 'scoped-admin';
        $password = 'Admin fixture password123!';
        db_update('admin', 'username', $username, ['password' => pacrypt($password), 'superadmin' => true]);
        $this->post('/login.php', ['fUsername' => $username, 'fPassword' => $password])->assertRedirect('/main.php');
        $state = session('pfa.admin');
        $this->get('/list.php?table=admin')->assertOk();

        db_update('admin', 'username', $username, ['superadmin' => false]);
        $this->get('/list.php?table=admin')->assertRedirect('/main.php');
        $this->get('/edit.php?table=admin')->assertRedirect('/main.php');
        $this->getJson('/list.php?table=admin')->assertForbidden();
        $this->get('/main.php')->assertOk();

        db_update('admin', 'username', $username, ['active' => false]);
        $this->get('/main.php')->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');

        db_execute('DELETE FROM '.table_by_key('admin').' WHERE username = ?', [$username]);
        $this->withSession(['pfa.admin' => $state])
            ->get('/main.php')->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
    }

    private function checkBackupAccess(): void
    {
        global $CONF;
        $url = '/backup.php';
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $CONF['backup'] = 'YES';
        $this->post($url)->assertForbidden();

        db_update('admin', 'username', 'scoped-admin', ['superadmin' => true]);
        $this->get($url)->assertRedirect('/login.php')->assertSessionMissing('pfa.admin');
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.language' => 'en']);
        $CONF['backup'] = 'NO';
        $this->get($url)->assertNotFound();
        $this->post($url)->assertNotFound();
        $this->get('/list.php?table=admin')->assertOk()->assertDontSee($url);

        $CONF['backup'] = 'YES';
        if (db_mysql() || db_pgsql()) {
            $this->get('/list.php?table=admin')->assertOk()->assertSee($url);
            $this->get($url)->assertOk()->assertSee('Download database dump');
            db_insert('admin_preferences', ['username' => 'scoped-admin', 'pref_key' => 'backup-test', 'pref_value' => 'saved-preference'], [], true);
            db_insert('broadcast_job', ['id' => 71, 'body' => 'saved-broadcast', 'status' => 'completed'], ['created'], true);
            db_insert('broadcast_job_domain', ['job_id' => 71, 'domain' => 'broadcast.test'], ['created'], true);
            db_insert('broadcast_recipient', ['job_id' => 71, 'recipient' => 'recipient@broadcast.test'], ['created'], true);
            $dump = $this->post($url)->assertOk()->assertDownload();
            $sql = $dump->streamedContent();
            self::assertStringContainsString('CREATE TABLE', $sql);
            self::assertStringContainsString('test_managed_mailboxes', $sql);
            self::assertStringContainsString(self::OWNER, $sql);
            foreach (['admin_preferences', 'broadcast_job', 'broadcast_job_domain', 'broadcast_recipient'] as $table) {
                self::assertStringContainsString('test_'.$table, $sql);
            }
            foreach (['saved-preference', 'saved-broadcast', 'recipient@broadcast.test'] as $value) {
                self::assertStringContainsString($value, $sql);
            }
        } else {
            $this->get($url)->assertNotFound();
            $this->post($url)->assertNotFound();
        }
        $CONF['backup'] = 'NO';
        db_update('admin', 'username', 'scoped-admin', ['superadmin' => false]);
    }

    public function test_web_overview_forms_smtp_mfa_and_recovery_use_the_same_mailbox(): void
    {
        $this->checkBackupAccess();
        app(PostfixAdmin::class)->labels('en');
        global $CONF;
        $username = self::OWNER;
        $auth = ['pfa.admin.username' => 'scoped-admin', 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'en'];
        $mailboxes = new Mailbox(0, 'scoped-admin');
        $row = $mailboxes->find(strtoupper($username));
        self::assertSame($username, $row['username']);
        self::assertArrayNotHasKey('password', $row);
        self::assertArrayNotHasKey('totp_secret', $row);
        self::assertNull($mailboxes->find(self::OTHER));
        self::assertSame([$username], array_keys($mailboxes->search(['active' => '1'], [], 1, 0)));
        $edit = '/edit.php?table=mailbox&edit='.rawurlencode($username);
        $this->withPortalSession($auth);
        $this->get('/list.php?table=mailbox')->assertOk()->assertSee($username)->assertDontSee(self::OTHER);
        $this->get('/list-virtual.php?domain=allowed.test&tab=mailbox')->assertOk()->assertSee($username);
        $this->get('/edit.php?table=mailbox&domain=allowed.test')->assertOk()->assertSee('value[local_part]', false);
        $this->get($edit)->assertOk()->assertSee('value[smtp_active]', false);
        $csv = $this->get('/list.php?table=mailbox&search%5Busername%5D='.rawurlencode($username).'&output=csv')
            ->assertOk()->streamedContent();
        self::assertStringContainsString($username, $csv);
        self::assertStringNotContainsString(self::OTHER, $csv);
        $this->post($edit, ['value' => ['smtp_active' => '0', 'name' => 'Renamed mailbox']])->assertRedirect();
        self::assertContains(db_query_one('SELECT smtp_active FROM test_managed_mailboxes WHERE username = ?', [$username])['smtp_active'], [0, '0', false, 'f']);

        db_update('mailbox', 'username', $username, ['totp_secret' => 'FIXTURE']);
        $this->get('/list-virtual.php?domain=allowed.test&tab=mailbox')
            ->assertOk()->assertSee('ti-shield-check')->assertDontSee('FIXTURE');
        $this->get($edit)->assertOk()->assertSee('reset_totp')->assertDontSee('FIXTURE');
        $this->post($edit, ['reset_totp' => '1'])->assertRedirect($edit);
        self::assertNull(db_query_one('SELECT totp_secret FROM test_managed_mailboxes WHERE username = ?', [$username])['totp_secret']);

        $this->post('/users/login.php', ['fUsername' => $username, 'fPassword' => 'Original fixture password'])
            ->assertRedirect('/users/main.php');
        $code = 'Synthetic mailbox recovery token';
        db_update('mailbox', 'username', $username, ['token' => pacrypt($code), 'token_validity' => date('Y-m-d H:i:s', time() + 600)]);
        $password = 'Recovered fixture password123!';
        $this->post('/users/password-change.php', [
            'fUsername' => $username, 'fCode' => $code, 'fPassword' => $password, 'fPassword2' => $password,
        ])->assertRedirect('/users/login.php');
        self::assertTrue((new Login('mailbox'))->login($username, $password));
        $this->get('/users/main.php')->assertRedirect('/users/login.php')->assertSessionMissing('pfa.mailbox');
        app(PostfixAdmin::class)->labels('en');
        self::assertFalse((new Mailbox)->recover($username, $code, '', $password, $password)['success']);

        $mailpit = getenv('PFA_TEST_MAILPIT_URL');
        if ($mailpit !== false) {
            $CONF['smtp_server'] = '127.0.0.1';
            $CONF['smtp_port'] = 1025;
            $CONF['smtp_type'] = 'plain';
            $CONF['smtp_username'] = '';
            $CONF['welcome_text'] = 'Welcome to your GitHub Actions test mailbox.';
        }

        $newAddress = 'web-create@allowed.test';
        $this->withPortalSession($auth)->post('/edit.php?table=mailbox', ['value' => [
            'local_part' => 'web-create', 'domain' => 'allowed.test', 'quota' => '10',
            'password' => $password, 'password2' => $password,
            'welcome_mail' => $mailpit === false ? '0' : '1',
        ]])->assertRedirect();
        self::assertNotNull($mailboxes->find($newAddress));
        if ($mailpit !== false) {
            $inbox = Http::timeout(5)->get($mailpit.'/api/v1/messages')->throw()->json('messages');
            $message = collect($inbox)->first(fn (array $message): bool => in_array($newAddress, array_column($message['To'], 'Address'), true));
            self::assertNotNull($message);
            $body = Http::timeout(5)->get($mailpit.'/api/v1/message/'.$message['ID'])->throw()->json('Text');
            self::assertSame($CONF['welcome_text'], trim($body));
        }
        $this->post('/editactive.php', ['table' => 'mailbox', 'id' => $newAddress, 'active' => '1'])->assertRedirect();
        self::assertContains(db_query_one('SELECT active FROM test_alias WHERE address = ?', [$newAddress])['active'], [1, '1', true, 't']);
        $delete = ['table' => 'mailbox', 'delete' => $newAddress];
        $revision = $this->post('/delete.php', $delete)->assertOk()->viewData('preview')['revision'];
        $this->post('/delete.php', $delete + ['revision' => $revision, 'confirmed' => '1'])->assertRedirect();
        self::assertNull($mailboxes->find($newAddress));
    }
}
