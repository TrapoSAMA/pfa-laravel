<?php

use App\Support\Pfa\AdminTokens;
use App\Support\Pfa\DomainDnsStatus;
use App\Support\Pfa\MaintenanceSchedule;
use App\Support\Pfa\Vacation;
use App\Support\PostfixAdmin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

app()->afterResolving(Schedule::class, (new MaintenanceSchedule)(...));

Artisan::command('pfa:api-token-cleanup', function (): int {
    app(PostfixAdmin::class)->boot();

    return AdminTokens::pruneIfDue() ? 0 : 1;
})->purpose('Remove expired administrator API tokens when due');

Artisan::command('pfa:domain-dns-check {--scheduled : Report inactive domains without failing the scheduled run} {--dry-run : Count domains without performing DNS lookups}', function (): int {
    if (! defined('POSTFIXADMIN_CLI')) {
        define('POSTFIXADMIN_CLI', 1);
    }
    $backend = app(PostfixAdmin::class);
    if (! $backend->hasSupportedSchema()) {
        $this->error('The Postfix Admin schema is unsupported.');

        return 1;
    }
    if (DomainDnsStatus::configuredMode() === 0) {
        $this->line('DNS status check is disabled.');

        return 0;
    }

    $domains = list_domains();
    if ($this->option('dry-run')) {
        $this->line(sprintf('Domains eligible for DNS refresh: %d.', count($domains)));

        return 0;
    }

    $backend->labels('en');
    $result = (new DomainDnsStatus)->refresh($domains);
    $this->line(sprintf('DNS status updated: %d active, %d inactive.', $result['active'], $result['inactive']));

    if ($this->option('scheduled') && $result['inactive'] > 0) {
        Log::notice('DNS check found inactive domains', ['count' => $result['inactive']]);

        return 0;
    }

    return $result['inactive'] > 0 ? 2 : 0;
})->purpose('Refresh the Postfix Admin DNS status');

Artisan::command('pfa:vacation-expire {--dry-run : Count expired entries without modifying them}', function (): int {
    if (! defined('POSTFIXADMIN_CLI')) {
        define('POSTFIXADMIN_CLI', 1);
    }
    $backend = app(PostfixAdmin::class);
    if (! $backend->hasSupportedSchema()) {
        $this->error('The Postfix Admin schema is unsupported.');

        return 1;
    }

    $vacation = app(Vacation::class);
    $expired = $vacation->expiredMailboxes();
    if ($this->option('dry-run')) {
        $this->line(sprintf('Expired vacation entries: %d.', count($expired)));

        return 0;
    }

    $backend->labels('en');
    $failed = 0;
    foreach ($expired as $mailbox) {
        try {
            if (! $vacation->expire($mailbox)) {
                $failed++;
            }
        } catch (Exception $error) {
            report($error);
            $failed++;
        }
    }
    if ($failed > 0) {
        $this->error(sprintf('Vacation removal failed for %d entries.', $failed));

        return 1;
    }

    return 0;
})->purpose('Deactivate expired Postfix Admin vacation replies');
