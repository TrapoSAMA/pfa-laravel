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
        self::assertFalse($create->init('outside@outside.test'));
        self::assertTrue($create->init('*@ALLOWED.TEST'));
        self::assertFalse($create->set(['goto' => ['@allowed.test']]));
        self::assertArrayHasKey('goto', $create->errormsg);
        self::assertTrue($create->init('*@ALLOWED.TEST'));
        self::assertTrue($create->set(['goto' => ['@outside.test'], 'goto_default' => '1']));
        self::assertTrue($create->save(), implode(' ', $create->errormsg));
        self::assertSame('@outside.test', get_admin_pref('scoped-admin', 'alias_goto_default'));
        self::assertFalse($create->init('over-quota@allowed.test'));
        self::assertTrue((new Alias(1))->forMailbox()->init('mailbox-over-quota@allowed.test'));

        $admin = new Alias(0, 'scoped-admin');
        self::assertTrue($admin->getList(['_' => 'outside']));
        self::assertSame(['@allowed.test'], array_keys($admin->result()));
        self::assertTrue($admin->init(self::OWNER));
        self::assertFalse($admin->delete());
        self::assertTrue($admin->init('@allowed.test'));
        self::assertFalse($admin->deleteIfInactive());
        self::assertTrue($admin->init('@allowed.test'));
        self::assertTrue($admin->set(['active' => false]));
        self::assertTrue($admin->save());
        self::assertTrue($admin->init('@allowed.test'));
        self::assertTrue($admin->deleteIfInactive());

        db_insert('alias', ['address' => 'postmaster@allowed.test', 'domain' => 'allowed.test', 'goto' => self::OWNER], throw_exceptions: true);
        self::assertTrue($admin->init('postmaster@allowed.test'));
        self::assertFalse($admin->set(['goto' => [self::OTHER]]));
        self::assertFalse($admin->delete());
        $global = new Alias(0, 'global-admin');
        self::assertTrue($global->init('postmaster@allowed.test'));
        self::assertTrue($global->delete());
    }

    public function test_mailbox_forwarding_rechecks_vacation_and_reuses_xmlrpc_and_web_operations(): void
    {
        global $CONF;
        $owner = self::OWNER;
        $vacation = Vacation::aliasTarget($owner);
        $update = new Alias(0, $owner, 0);
        self::assertFalse($update->init(self::OTHER));
        self::assertTrue($update->init($owner));
        self::assertTrue($update->set(['goto' => ['first@outside.test', $vacation], 'goto_mailbox' => true, 'active' => false]));
        db_update('alias', 'address', $owner, ['goto' => "$owner,$vacation"]);
        self::assertTrue($update->save());
        $row = db_query_one('SELECT goto, active FROM test_address_aliases WHERE address = ?', [$owner]);
        self::assertSame("first@outside.test,$vacation,$owner", $row['goto']);
        self::assertContains($row['active'], [true, 1, '1', 't']);

        $proxy = new AliasProxy($owner);
        self::assertSame(['first@outside.test'], $proxy->get());
        self::assertTrue($proxy->hasStoreAndForward());
        self::assertTrue($proxy->update(['second@outside.test'], 'remote_only'));
        self::assertFalse($proxy->hasStoreAndForward());

        $this->withSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => $owner, 'pfa.virtual.domain' => 'allowed.test', 'pfa.language' => 'en']);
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
