<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\PostfixAdmin;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

final class MaintenanceSchedule
{
    public function __invoke(Schedule $schedule): void
    {
        if (! config('postfixadmin.configured')) {
            return;
        }

        app(PostfixAdmin::class)->boot();

        if (Config::bool('vacation')) {
            $this->task($schedule->command('pfa:vacation-expire'), 'vacation_expire', 15);
        }
        if (Config::bool('fetchmail')) {
            $ini = Config::read_string('fetchmail_scheduler_config');
            if (is_file($ini)) {
                $command = escapeshellarg(PHP_BINARY).' scripts/fetchmail.php --config '.escapeshellarg($ini);
                $this->task($schedule->exec($command), 'fetchmail', 15);
            }
        }
        if (DomainDnsStatus::configuredMode() !== 0) {
            $this->task($schedule->command('pfa:domain-dns-check --scheduled'), 'domain_dns_check', 60);
        }
        if (Config::bool('api_enabled')) {
            $this->task($schedule->command('pfa:api-token-cleanup'), 'api_cleanup', 60);
        }
    }

    public static function interval(string $name, int $default): int
    {
        $minutes = filter_var(Config::read($name.'_interval_minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($minutes) ? $minutes : $default;
    }

    private function task(Event $event, string $name, int $default): void
    {
        $minutes = self::interval($name, $default);

        if ($minutes === 60) {
            $event->hourly();
        } elseif (60 % $minutes === 0) {
            $event->cron("*/{$minutes} * * * *");
        } else {
            // A cron step restarts every hour, so use elapsed minutes for other periods.
            $event->everyMinute()->when(static fn (): bool => intdiv(now()->getTimestamp(), 60) % $minutes === 0);
        }

        $event->name($name)->withoutOverlapping()->runInBackground()
            ->onFailure(static function () use ($name): void {
                Log::error('Postfix Admin scheduled task failed', ['task' => $name]);
            });
    }
}
