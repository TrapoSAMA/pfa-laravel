<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\MaintenanceSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MaintenanceScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        global $CONF;
        config(['postfixadmin.configured' => true]);
        require_once base_path('pfa-config/config.inc.php');
        $CONF = array_replace($CONF, [
            'configured' => true, 'vacation' => 'YES', 'fetchmail' => 'YES',
            'domain_dns_status_check' => 2, 'api_enabled' => true,
            'fetchmail_scheduler_config' => __FILE__,
        ]);
    }

    public function test_artisan_registers_the_four_independent_tasks(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('pfa:vacation-expire')
            ->expectsOutputToContain('scripts/fetchmail.php')
            ->expectsOutputToContain('pfa:domain-dns-check')
            ->expectsOutputToContain('pfa:api-token-cleanup')->assertSuccessful();
    }

    public function test_defaults_locks_and_failure_reporting(): void
    {
        $schedule = new Schedule;
        (new MaintenanceSchedule)($schedule);
        $events = $schedule->events();
        self::assertSame(['*/15 * * * *', '*/15 * * * *', '0 * * * *', '0 * * * *'], array_column($events, 'expression'));
        foreach ($events as $event) {
            self::assertTrue($event->runInBackground);
            self::assertTrue($event->withoutOverlapping);
        }
        self::assertTrue($events[0]->mutex->create($events[0]));
        self::assertTrue($events[0]->shouldSkipDueToOverlapping());
        self::assertFalse($events[1]->shouldSkipDueToOverlapping());
        Log::shouldReceive('error')->once()->with('Postfix Admin scheduled task failed', ['task' => 'vacation_expire']);
        $events[0]->finish($this->app, 1);
        self::assertFalse($events[0]->shouldSkipDueToOverlapping());
    }

    public function test_disabled_modules_missing_ini_and_unconfigured_installation(): void
    {
        global $CONF;
        $schedule = new Schedule;
        $register = new MaintenanceSchedule;
        config(['postfixadmin.configured' => false]);
        $register($schedule);
        self::assertSame([], $schedule->events());
        config(['postfixadmin.configured' => true]);
        $CONF['api_enabled'] = false;
        $CONF['vacation'] = 'NO';
        $CONF['domain_dns_status_check'] = 0;
        $CONF['fetchmail_scheduler_config'] = __FILE__.'.missing';
        $register($schedule);
        self::assertSame([], $schedule->events());
        $CONF['fetchmail_scheduler_config'] = __FILE__;
        $CONF['fetchmail'] = 'NO';
        $register($schedule);
        self::assertSame([], $schedule->events());
    }

    public function test_custom_intervals_across_the_hour_and_invalid_defaults(): void
    {
        global $CONF;
        $CONF['vacation_expire_interval_minutes'] = 45;
        $CONF['fetchmail_interval_minutes'] = 5;
        $CONF['domain_dns_check_interval_minutes'] = 0;
        $schedule = new Schedule;
        (new MaintenanceSchedule)($schedule);
        [$vacation, $fetchmail, $dns] = $schedule->events();
        self::assertSame('*/5 * * * *', $fetchmail->expression);
        self::assertSame('0 * * * *', $dns->expression);
        $this->travelTo(now()->setTimestamp(2700));
        self::assertTrue($vacation->filtersPass($this->app));
        $this->travel(15)->minutes();
        self::assertFalse($vacation->filtersPass($this->app));
        $this->travel(30)->minutes();
        self::assertTrue($vacation->filtersPass($this->app));
    }
}
