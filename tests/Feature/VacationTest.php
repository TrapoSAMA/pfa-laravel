<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\Vacation;
use App\Support\PostfixAdmin;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class VacationTest extends TestCase
{
    private const OWNER = 'owner@allowed.test';

    private const OTHER = 'outside@outside.test';

    private const SECRET = "Fixture %'\\ password ";

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $database = tempnam(sys_get_temp_dir(), 'pfa-vacation-');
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
            'database_tables' => ['vacation' => 'autoresponses'],
            'vacation' => 'YES',
            'vacation_control' => 'YES',
            'vacation_control_admin' => 'YES',
            'vacation_domain' => 'reply.example.test',
            'vacation_config' => $database.'.ini',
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
            $this->seedAlias(['address' => $mailbox, 'goto' => $mailbox.',forward@example.test', 'domain' => $domain]);
        }
        db_insert('admin', ['username' => 'scoped-admin', 'password' => 'unused'], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'allowed.test'], ['created'], true);
    }

    public function test_only_the_active_global_role_grants_cross_domain_access(): void
    {
        $vacation = app(Vacation::class);
        db_insert('domain', ['domain' => 'ALL', 'description' => '', 'transport' => ''], throw_exceptions: true);
        db_insert('domain_admins', ['username' => 'scoped-admin', 'domain' => 'ALL'], ['created'], true);
        self::assertFalse($vacation->allows('scoped-admin', self::OTHER, true));
        db_connect()->exec("UPDATE test_admin SET superadmin = 1 WHERE username = 'scoped-admin'");
        self::assertTrue($vacation->allows('scoped-admin', self::OTHER, true));
        db_connect()->exec("UPDATE test_admin SET active = 0 WHERE username = 'scoped-admin'");
        self::assertFalse($vacation->allows('scoped-admin', self::OTHER, true));
    }

    public function test_interval_conversions_and_limits(): void
    {
        $vacation = app(Vacation::class);
        foreach ([0, 1, 900, 86400, 604800, 43200, 259200] as $seconds) {
            $form = $vacation->intervalForm($seconds);
            self::assertSame($seconds, $vacation->intervalSeconds($form['selection'], $form['amount'], $form['unit'], $seconds));
        }
        foreach (['0', '-1', '1.5', '24856', '999999999999999999999'] as $bad) {
            self::assertNull($vacation->intervalSeconds('custom', $bad, 'days', 0));
        }
        self::assertNull($vacation->intervalSeconds('custom', '1', 'weeks', 0));
        self::assertNull($vacation->intervalSeconds('900', '', '', 0));
        self::assertSame(259200, $vacation->intervalSeconds('custom', '3', 'days', 0));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function test_enable_disable_and_expiration_preserve_forwarding_and_notification_consistency(): void
    {
        $vacation = app(Vacation::class);
        $owner = self::OWNER;
        $from = new DateTimeImmutable('+1 day');
        $until = new DateTimeImmutable('+2 days');
        $this->assertFalse($vacation->enable('scoped-admin', self::OTHER, true, 'Away', '', 0, $from, $until));
        $this->assertFalse($vacation->enable($owner, $owner, false, 'Away', '', 0, $until, $from));
        $this->assertFalse($vacation->enable($owner, $owner, false, 'Away', '', 0, $from, new DateTimeImmutable('-1 day')));
        $this->assertTrue($vacation->enable('scoped-admin', $owner, true, 'Away', "Line 1\nLine 2", 86400, $from, $until));
        $this->assertTrue($vacation->isAway($owner));
        $this->assertSame("Line 1\nLine 2", $vacation->details($owner)['body']);
        $this->assertSame(86400, (int) $vacation->details($owner)['interval_time']);
        $this->assertSame($until->format('Y-m-d H:i:s'), (new DateTimeImmutable($vacation->details($owner)['activeUntil']))->format('Y-m-d H:i:s'));
        db_insert('vacation_notification', ['on_vacation' => $owner, 'notified' => 'fixture@example.test'], ['notified_at'], throw_exceptions: true);

        db_connect()->exec("CREATE TRIGGER reject_vacation_alias BEFORE UPDATE ON test_alias_base BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $this->assertFalse($vacation->enable($owner, $owner, false, 'Change', '', 0, $from, $until));
        $this->assertSame('Away', $vacation->details($owner)['subject']);
        $this->assertCount(1, db_query_all('SELECT notified FROM test_vacation_notification'));
        db_connect()->exec('DROP TRIGGER reject_vacation_alias');

        $this->assertTrue($vacation->expire($owner));
        $this->assertTrue($vacation->isAway($owner));
        db_update('vacation', 'email', $owner, ['activeuntil' => '2001-01-01 00:00:00']);
        $this->artisan('pfa:vacation-expire', ['--dry-run' => true])->expectsOutput('Expired vacation entries: 1.')->assertSuccessful();
        $this->assertTrue($vacation->isAway($owner));
        $this->artisan('pfa:vacation-expire')->assertSuccessful();
        $this->assertFalse($vacation->isAway($owner));
        $this->assertFalse($vacation->details($owner)['active']);
        $this->assertSame([], db_query_all('SELECT notified FROM test_vacation_notification'));
        $this->assertEqualsCanonicalizing([$owner, 'forward@example.test'], array_column(db_query_all('SELECT goto FROM test_alias WHERE address = ?', [$owner]), 'goto'));
    }

    public function test_web_and_service_use_the_same_vacation_operations(): void
    {
        global $CONF;
        $owner = self::OWNER;
        $this->withPortalSession(['pfa.admin.username' => 'scoped-admin', 'pfa.mailbox.username' => $owner, 'pfa.language' => 'en']);
        $this->get('/vacation.php?username='.rawurlencode(self::OTHER))->assertForbidden();
        $this->get('/vacation.php?username='.rawurlencode($owner))->assertOk()->assertSee('fSubject');
        $url = '/users/vacation.php';
        foreach ([false, true] as $modern) {
            $CONF['modern_ui'] = $modern;
            $this->get($url)->assertOk()->assertSee('fActiveUntil');
        }
        $payload = [
            'action' => 'fChange', 'fSubject' => 'Fixture vacation', 'fBody' => 'Fixture body', 'fInterval_Time' => 'not a choice',
            'fActiveFrom' => (new DateTimeImmutable('+1 day'))->format('Y-m-d\TH:i'),
            'fActiveUntil' => (new DateTimeImmutable('+2 days'))->format('Y-m-d\TH:i'),
        ];
        $this->post($url, $payload)->assertOk()->assertSee('Invalid value');
        $payload['fInterval_Time'] = 'custom';
        $payload['fIntervalUnit'] = 'hours';
        $payload['fIntervalAmount'] = '12';
        $this->post($url, $payload)->assertRedirect('/users/main.php');
        $this->get($url)->assertOk()->assertSee('value="custom" selected', false)->assertSee('value="12"', false);
        $payload['fIntervalAmount'] = '0';
        $this->post($url, $payload)->assertOk()->assertSee('Invalid value');
        app(PostfixAdmin::class)->labels('en');
        $service = app(Vacation::class);
        $this->assertTrue($service->supported());
        $this->assertTrue($service->isAway($owner));
        $this->assertSame('Fixture vacation', $service->details($owner)['subject']);
        $this->assertSame(43200, (int) $service->details($owner)['interval_time']);
        $payload['fIntervalAmount'] = '3';
        $payload['fIntervalUnit'] = 'days';
        $this->post('/vacation.php?username='.rawurlencode($owner), $payload)->assertRedirect();
        $this->assertSame(259200, (int) $service->details($owner)['interval_time']);
        $this->get($url)->assertOk()->assertSee('value="days" selected', false)->assertSee('value="3"', false);
        app(PostfixAdmin::class)->labels('en');
        $this->assertTrue($service->disable($owner, $owner));
        $this->assertFalse($service->isAway($owner));
        $this->assertTrue($service->enable($owner, $owner, false, 'Fixture', 'Reply', 0, new DateTimeImmutable('yesterday'), $service->defaultEnd()));
        $this->assertTrue($service->isAway($owner));
        $CONF['vacation_control'] = 'NO';
        $this->get($url)->assertForbidden();
        app(PostfixAdmin::class)->labels('en');
        $this->assertFalse($service->disable($owner, $owner));
    }
}
