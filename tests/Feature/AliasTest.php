<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\Alias;
use App\Support\Pfa\MailboxForwarding;
use App\Support\Pfa\Vacation;
use App\Support\PostfixAdmin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AliasTest extends TestCase
{
    private const OWNER = 'owner@allowed.test';

    private const OTHER = 'outside@outside.test';

    private const SECRET = "Fixture %'\\ password ";

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-address-alias-');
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
            'database_tables' => ['alias' => 'address_aliases'],
            'alias_control_admin' => 'YES',
            'special_alias_control' => 'NO',
            'default_aliases' => ['postmaster' => 'root'],
            'recipient_delimiter' => '+',
            'vacation_domain' => 'reply.example.test',
            'mailbox_postedit_script' => '',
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
            $this->seedAlias(['address' => $mailbox, 'domain' => $domain, 'goto' => $mailbox]);
        }
        db_insert('admin', ['username' => 'scoped-admin', 'password' => 'unused'], throw_exceptions: true);
        db_insert('admin', ['username' => 'global-admin', 'password' => 'unused', 'superadmin' => true], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'allowed.test'], ['created'], true);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_upgrade_splits_legacy_lists_and_keeps_the_mapped_postfix_view(): void
    {
        $db = db_connect();
        $db->exec('DROP VIEW test_address_aliases');
        $db->exec('DROP TABLE test_alias_destination');
        $db->exec('ALTER TABLE test_alias_base RENAME TO test_address_aliases');
        $db->exec("ALTER TABLE test_address_aliases ADD COLUMN goto TEXT NOT NULL DEFAULT ''");
        $db->exec("UPDATE test_address_aliases SET goto = address");
        $db->exec("UPDATE test_config SET value = '1863' WHERE name = 'version'");
        $db->exec("UPDATE test_address_aliases SET goto = 'one@example.org, two@example.org,one@example.org,', description = 'keep me' WHERE address = 'owner@allowed.test'");
        $db->exec('DROP TABLE test_vacation_notification');
        $db->exec('CREATE TABLE test_vacation_notification(on_vacation TEXT REFERENCES vacation(email) ON DELETE CASCADE, notified TEXT)');
        $db->exec("UPDATE test_address_aliases SET goto = '".str_repeat('a', 256)."' WHERE address = 'outside@outside.test'");
        try {
            upgrade_1864();
            self::fail('An oversized destination must not be truncated.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('exceeding 255', $error->getMessage());
        }
        self::assertSame(1863, check_db_version(false));
        self::assertSame(2, (int) $db->query('SELECT COUNT(*) FROM test_address_aliases')->fetchColumn());
        $db->exec("UPDATE test_address_aliases SET goto = address, active = 0 WHERE address = 'outside@outside.test'");
        upgrade_1864();
        self::assertSame(1864, check_db_version(false));
        self::assertSame('test_vacation', $db->query('PRAGMA foreign_key_list(test_vacation_notification)')->fetch()['table']);
        self::assertFalse(_sqlite_field_exists('test_alias_base', 'goto'));
        self::assertSame(['one@example.org', 'two@example.org'], $db->query("SELECT goto FROM test_address_aliases WHERE active = '1' AND description = 'keep me' ORDER BY goto")->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(3, (int) $db->query('SELECT COUNT(*) FROM test_alias_destination')->fetchColumn());
        $db->exec("DELETE FROM test_alias_base WHERE address = 'owner@allowed.test'");
        self::assertSame([self::OTHER], $db->query('SELECT destination FROM test_alias_destination')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function test_alias_operations_are_independent_of_the_compatibility_view(): void
    {
        db_connect()->exec('DROP VIEW test_address_aliases');
        $address = 'sales@allowed.test';
        $targets = ['a@outside.test', 'b@outside.test'];
        $create = new Alias(1, 'scoped-admin');
        self::assertTrue($create->create($address, ['goto' => $targets])['saved']);
        $aliases = new Alias(0, 'scoped-admin');
        $results = $aliases->search(['_' => 'outside.test']);
        self::assertSame([$address], array_keys($results));
        self::assertSame($targets, $results[$address]['goto']);
        self::assertSame([$address], array_keys($aliases->search(['goto' => $targets[1]])));
        self::assertTrue($aliases->update($address, ['active' => false])['saved']);
        self::assertSame($targets, $aliases->find($address)['goto']);
        self::assertTrue($aliases->update($address, ['goto' => [$targets[1]]])['saved']);
        self::assertSame([$targets[1]], $aliases->find($address)['goto']);
        self::assertTrue($aliases->remove($address)['saved']);
        self::assertNull(db_query_one('SELECT address FROM test_alias_destination WHERE address = ?', [$address]));
    }

    public function test_create_and_delete_preserve_scope_quota_preferences_and_mailbox_aliases(): void
    {
        db_update('domain', 'domain', 'allowed.test', ['aliases' => 1]);
        $create = new Alias(1, 'scoped-admin');
        self::assertFalse($create->create('outside@outside.test', ['goto' => ['@allowed.test']])['saved']);
        $invalid = $create->create('*@ALLOWED.TEST', ['goto' => ['@allowed.test']]);
        self::assertFalse($invalid['saved']);
        self::assertArrayHasKey('goto', $invalid['errors']);
        self::assertTrue($create->create('*@ALLOWED.TEST', ['goto' => ['@outside.test'], 'goto_default' => '1'])['saved']);
        self::assertSame('@outside.test', get_admin_pref('scoped-admin', 'alias_goto_default'));
        self::assertFalse($create->create('over-quota@allowed.test', ['goto' => [self::OWNER]])['saved']);
        self::assertNull((new Alias(0, 'scoped-admin'))->find(self::OWNER));

        $admin = new Alias(0, 'scoped-admin');
        self::assertSame(['@allowed.test'], array_keys($admin->search(['_' => 'outside'])));
        self::assertFalse($admin->remove(self::OWNER)['saved']);
        self::assertFalse($admin->remove('@allowed.test', inactiveOnly: true)['saved']);
        self::assertTrue($admin->update('@allowed.test', ['active' => false])['saved']);
        self::assertTrue($admin->remove('@allowed.test', inactiveOnly: true)['saved']);

        $this->seedAlias(['address' => 'postmaster@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER]);
        self::assertFalse($admin->update('postmaster@allowed.test', ['goto' => [self::OTHER]])['saved']);
        self::assertFalse($admin->remove('postmaster@allowed.test')['saved']);
        $global = new Alias(0, 'global-admin');
        self::assertTrue($global->remove('postmaster@allowed.test')['saved']);
    }

    public function test_alias_warning_follows_domain_alias_support(): void
    {
        global $CONF;
        $this->seedAlias(['address' => 'news@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER, 'active' => true]);
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'es']);
        $url = '/edit.php?table=alias&edit=news%40allowed.test';
        $warning = 'Si desactivas este alias, también dejará de funcionar en los dominios alias.';
        $CONF['alias_domain'] = 'YES';
        $response = $this->get($url)->assertOk()->assertSee($warning)->assertSee('aria-describedby="field-active-help"', false);
        $CONF['alias_domain'] = 'NO';
        $this->get($url)->assertOk()->assertDontSee($warning)->assertDontSee('field-active-help');
    }

    public function test_explicit_alias_reads_share_scope_and_filtered_exports(): void
    {
        foreach ([['news@allowed.test', 'allowed.test', true], ['old@allowed.test', 'allowed.test', false],
            ['news@outside.test', 'outside.test', true]] as [$address, $domain, $active]) {
            $this->seedAlias(['address' => $address, 'domain' => $domain, 'goto' => self::OWNER, 'active' => $active]);
        }
        $aliases = new Alias(0, 'scoped-admin');
        self::assertSame('news@allowed.test', $aliases->find('NEWS@ALLOWED.TEST')['address']);
        self::assertNull($aliases->find('news@outside.test'));
        self::assertSame(['news@allowed.test'], array_keys($aliases->search(['active' => 1], [], 1, 0)));

        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'en']);
        $url = '/list.php?table=alias&search%5Bactive%5D=1';
        $this->get($url)->assertOk()->assertSee('news@allowed.test')->assertDontSee('old@allowed.test')->assertDontSee('news@outside.test');
        $csv = $this->get($url.'&output=csv')->assertOk()->streamedContent();
        self::assertStringContainsString('news@allowed.test', $csv);
        self::assertStringNotContainsString('old@allowed.test', $csv);
        self::assertStringNotContainsString('news@outside.test', $csv);
    }

    public function test_mailbox_forwarding_is_separate_from_aliases_and_restores_delivery(): void
    {
        global $CONF;
        $CONF['alias_domain'] = 'YES';
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => self::OWNER, 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'es']);
        $url = '/edit.php?table=forwarding&edit='.rawurlencode(self::OWNER);
        $this->get('/edit.php?table=alias')->assertOk()->assertSee('Para crear un alias general');
        $this->get('/edit.php?table=forwarding')->assertNotFound();
        $this->get('/list-virtual.php?domain=allowed.test&tab=mailbox')->assertOk()->assertSee('title="Reenvío"', false);
        $form = $this->get($url)->assertOk()->assertSee('Editar configuración de reenvío')
            ->assertSee('Guardar copia local')->assertSee('Reenvío activo')
            ->assertSee('Si desactivas el reenvío, también se desactivará para las direcciones equivalentes en los dominios alias.')
            ->assertDontSee('Para crear un alias general')->assertDontSee('value[description]', false)
            ->assertSee('aria-describedby="field-active-help"', false);
        $dom = new \DOMDocument;
        $dom->loadHTML($form->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new \DOMXPath($dom);
        self::assertCount(2, $xpath->query('//*[@data-forwarding-options]//input[@type="checkbox"]'));
        $this->get(str_replace('forwarding', 'alias', $url))->assertOk()->assertSee('data-forwarding-options', false);
        $this->get('/users'.$url)->assertOk()->assertSee('value[goto_mailbox]', false)->assertDontSee('value[active]', false);
        app(PostfixAdmin::class)->labels('es');
        $forward = new MailboxForwarding(0, 'scoped-admin');
        self::assertNull($forward->find(self::OTHER));
        self::assertFalse($forward->update(self::OTHER, ['goto' => [self::OWNER]])['saved']);
        self::assertFalse($forward->create('new@allowed.test', [])['saved']);
        self::assertFalse($forward->remove(self::OWNER)['saved']);
        self::assertFalse($forward->update(self::OWNER, ['goto' => [self::OWNER]])['saved']);
        self::assertFalse($forward->update(self::OWNER, ['goto' => ['*@outside.test']])['saved']);
        $this->post($url, ['value' => ['goto' => 'a@outside.test', 'goto_mailbox' => '0', 'active' => '0']])->assertRedirect();
        self::assertSame(0, $forward->find(self::OWNER)['active']);
        self::assertSame(1, (int) db_query_one('SELECT active FROM test_mailbox WHERE username = ?', [self::OWNER])['active']);
        self::assertSame(0, $forward->find(self::OWNER)['goto_mailbox']);
        $this->post($url, ['value' => ['goto' => '', 'goto_mailbox' => '0', 'active' => '1']])->assertRedirect();
        self::assertSame([], $forward->find(self::OWNER)['goto']);
        self::assertSame(1, $forward->find(self::OWNER)['goto_mailbox']);
        app(PostfixAdmin::class)->labels('es');
        self::assertFalse((new Alias(0, 'scoped-admin'))->update(self::OWNER, ['active' => false])['saved']);
        $CONF['alias_control_admin'] = 'NO';
        $CONF['alias_control'] = 'NO';
        app(PostfixAdmin::class)->labels('en');
        self::assertNull($forward->find(self::OWNER));
        self::assertNull((new MailboxForwarding(0, 'global-admin'))->find(self::OWNER));
    }

    public function test_user_forwarding_setting_controls_only_self_service(): void
    {
        global $CONF;
        $this->withPortalSession(['pfa.mailbox.username' => self::OWNER, 'pfa.language' => 'en']);
        $handler = new MailboxForwarding(0, self::OWNER, 0);
        self::assertTrue(MailboxForwarding::userEnabled());
        $this->get('/users/main.php')->assertOk()->assertSee('table=forwarding');
        $CONF['edit_user_forwarding'] = 'NO';
        app(PostfixAdmin::class)->labels('en');
        $this->get('/users/main.php')->assertOk()->assertDontSee('table=forwarding');
        foreach (['forwarding', 'alias'] as $table) {
            $url = '/users/edit.php?table='.$table.'&edit='.rawurlencode(self::OWNER);
            $this->get($url)->assertForbidden();
            $this->post($url, ['value' => ['goto' => 'other@outside.test']])->assertForbidden();
        }
        app(PostfixAdmin::class)->labels('en');
        self::assertNull($handler->find(self::OWNER));
        self::assertFalse($handler->update(self::OWNER, ['goto' => ['other@outside.test']])['saved']);
        self::assertNotNull((new MailboxForwarding(0, 'scoped-admin'))->find(self::OWNER));
    }

    public function test_forwarding_cli_edits_only_mailbox_routes(): void
    {
        $this->artisan('pfa:manage', ['module' => 'forwarding', 'task' => 'update', 'arguments' => [self::OWNER, 'goto=a@outside.test', 'goto_mailbox=0']])->assertSuccessful();
        $forwarding = new MailboxForwarding;
        self::assertSame(['a@outside.test'], $forwarding->find(self::OWNER)['goto']);
        self::assertSame(0, $forwarding->find(self::OWNER)['goto_mailbox']);
        $this->artisan('pfa:manage', ['module' => 'forwarding', 'task' => 'view', 'arguments' => [self::OWNER]])->assertSuccessful();
        $this->artisan('pfa:manage', ['module' => 'forwarding', 'task' => 'delete', 'arguments' => [self::OWNER]])->assertExitCode(2);
    }

    public function test_mailbox_forwarding_rechecks_vacation_and_preserves_local_delivery_in_web_forms(): void
    {
        $owner = self::OWNER;
        $vacation = Vacation::aliasTarget($owner);
        $update = new MailboxForwarding(0, $owner, 0);
        self::assertNull($update->find(self::OTHER));
        self::assertNotNull($update->find($owner));
        db_insert('alias_destination', ['address' => $owner, 'destination' => $vacation], [], true);
        self::assertTrue($update->update($owner, ['goto' => ['first@outside.test', $vacation], 'goto_mailbox' => true, 'active' => false])['saved']);
        $row = db_query_one('SELECT goto, active FROM test_address_aliases WHERE address = ?', [$owner]);
        self::assertEqualsCanonicalizing(['first@outside.test', $vacation, $owner], array_column(db_query_all('SELECT goto FROM test_address_aliases WHERE address = ?', [$owner]), 'goto'));
        self::assertContains($row['active'], [true, 1, '1', 't']);

        self::assertSame(['first@outside.test'], $update->find($owner)['goto']);
        self::assertTrue($update->update($owner, ['goto' => ['second@outside.test'], 'goto_mailbox' => false])['saved']);
        self::assertFalse((bool) $update->find($owner)['goto_mailbox']);

        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => $owner, 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'en']);
        $this->get('/edit.php?table=alias')->assertOk()->assertSee('value[localpart]', false);
        $this->get('/users/edit.php?table=alias&edit='.rawurlencode($owner))->assertOk()->assertSee('value[goto_mailbox]', false)->assertDontSee($vacation);
        $this->get('/list.php?table=alias')->assertOk()->assertDontSee($owner);
        $this->post('/users/edit.php?table=alias&edit='.rawurlencode($owner), [
            'value' => ['goto' => "second@outside.test\nthird@outside.test", 'goto_mailbox' => '1'],
        ])->assertRedirect('/users/main.php');
        self::assertEqualsCanonicalizing(['second@outside.test', 'third@outside.test', $vacation, $owner], array_column(db_query_all('SELECT goto FROM test_address_aliases WHERE address = ?', [$owner]), 'goto'));
    }
}
