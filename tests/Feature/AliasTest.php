<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\Alias;
use App\Support\Pfa\Vacation;
use App\Support\PostfixAdmin;
use App\Support\XmlRpc\AliasProxy;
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
            'edit_alias' => 'YES',
            'alias_control_admin' => 'YES',
            'special_alias_control' => 'NO',
            'default_aliases' => ['postmaster' => 'root'],
            'recipient_delimiter' => '+',
            'vacation_domain' => 'reply.example.test',
            'mailbox_postedit_script' => '',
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
            db_insert('alias', ['address' => $mailbox, 'domain' => $domain, 'goto' => $mailbox], throw_exceptions: true);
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
        self::assertTrue((new Alias(1))->forMailbox()->create('mailbox-over-quota@allowed.test', ['goto' => [self::OWNER]])['saved']);

        $admin = new Alias(0, 'scoped-admin');
        self::assertSame(['@allowed.test'], array_keys($admin->search(['_' => 'outside'])));
        self::assertFalse($admin->remove(self::OWNER)['saved']);
        self::assertFalse($admin->remove('@allowed.test', inactiveOnly: true)['saved']);
        self::assertTrue($admin->update('@allowed.test', ['active' => false])['saved']);
        self::assertTrue($admin->remove('@allowed.test', inactiveOnly: true)['saved']);

        db_insert('alias', ['address' => 'postmaster@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER], throw_exceptions: true);
        self::assertFalse($admin->update('postmaster@allowed.test', ['goto' => [self::OTHER]])['saved']);
        self::assertFalse($admin->remove('postmaster@allowed.test')['saved']);
        $global = new Alias(0, 'global-admin');
        self::assertTrue($global->remove('postmaster@allowed.test')['saved']);
    }

    public function test_alias_warning_follows_domain_alias_support(): void
    {
        global $CONF;
        db_insert('alias', ['address' => 'news@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER, 'active' => true], throw_exceptions: true);
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'es']);
        $url = '/edit.php?table=alias&edit=news%40allowed.test';
        $warning = 'Si desactivas este reenvío, también dejará de funcionar para las direcciones de dominios alias que lo utilicen.';
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $CONF['alias_domain'] = 'YES';
            $response = $this->get($url)->assertOk()->assertSee($warning)->assertSee('aria-describedby="field-active-help"', false);
            $CONF['alias_domain'] = 'NO';
            $this->get($url)->assertOk()->assertDontSee($warning)->assertDontSee('field-active-help');
        }
    }

    public function test_explicit_alias_reads_share_scope_and_filtered_exports(): void
    {
        foreach ([['news@allowed.test', 'allowed.test', true], ['old@allowed.test', 'allowed.test', false],
            ['news@outside.test', 'outside.test', true]] as [$address, $domain, $active]) {
            db_insert('alias', ['address' => $address, 'domain' => $domain, 'goto' => self::OWNER, 'active' => $active], throw_exceptions: true);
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

    public function test_mailbox_forwarding_rechecks_vacation_and_reuses_xmlrpc_and_web_operations(): void
    {
        global $CONF;
        $owner = self::OWNER;
        $vacation = Vacation::aliasTarget($owner);
        $update = new Alias(0, $owner, 0);
        self::assertNull($update->find(self::OTHER));
        self::assertNotNull($update->find($owner));
        db_update('alias', 'address', $owner, ['goto' => "$owner,$vacation"]);
        self::assertTrue($update->update($owner, ['goto' => ['first@outside.test', $vacation], 'goto_mailbox' => true, 'active' => false])['saved']);
        $row = db_query_one('SELECT goto, active FROM test_address_aliases WHERE address = ?', [$owner]);
        self::assertSame("first@outside.test,$vacation,$owner", $row['goto']);
        self::assertContains($row['active'], [true, 1, '1', 't']);

        $proxy = new AliasProxy($owner);
        self::assertSame(['first@outside.test'], $proxy->get());
        self::assertTrue($proxy->hasStoreAndForward());
        self::assertTrue($proxy->update(['second@outside.test'], 'remote_only'));
        self::assertFalse($proxy->hasStoreAndForward());

        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => $owner, 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'en']);
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get('/edit.php?table=alias')->assertOk()->assertSee('value[localpart]', false);
            $this->get('/users/edit.php?table=alias&edit='.rawurlencode($owner))->assertOk()->assertSee('value[goto_mailbox]', false)->assertDontSee($vacation);
            $this->get('/list.php?table=alias')->assertOk()->assertDontSee($owner);
        }
        $this->post('/users/edit.php?table=alias&edit='.rawurlencode($owner), [
            'value' => ['goto' => "second@outside.test\nthird@outside.test", 'goto_mailbox' => '1'],
        ])->assertRedirect('/users/main.php');
        self::assertSame("second@outside.test,third@outside.test,$vacation,$owner", db_query_one('SELECT goto FROM test_address_aliases WHERE address = ?', [$owner])['goto']);
    }
}
