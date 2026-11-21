<?php

use App\Support\Pfa\DomainDnsStatus;
use App\Support\Pfa\VacationHandler;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('pfa:domain-dns-check {--dry-run : Count domains without performing DNS lookups}', function (): int {
    if (! defined('POSTFIXADMIN_CLI')) {
        define('POSTFIXADMIN_CLI', 1);
    }
    $backend = app(\App\Support\PostfixAdmin::class);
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

    return $result['inactive'] > 0 ? 2 : 0;
})->purpose('Refresh the Postfix Admin DNS status');

Artisan::command('pfa:vacation-expire {--dry-run : Count expired entries without modifying them}', function (): int {
    if (! defined('POSTFIXADMIN_CLI')) {
        define('POSTFIXADMIN_CLI', 1);
    }
    $backend = app(\App\Support\PostfixAdmin::class);
    if (! $backend->hasSupportedSchema()) {
        $this->error('The Postfix Admin schema is unsupported.');

        return 1;
    }

    $table = table_by_key('vacation');
    $now = db_sqlite() ? "datetime('now')" : 'NOW()';
    $expired = db_query_all("SELECT email FROM $table WHERE activeuntil <= $now AND active = :active", ['active' => true]);
    if ($this->option('dry-run')) {
        $this->line(sprintf('Expired vacation entries: %d.', count($expired)));

        return 0;
    }

    $backend->labels('en');
    $failed = 0;
    foreach ($expired as $row) {
        try {
            if (! (new VacationHandler($row['email']))->remove()) {
                $failed++;
            }
        } catch (\Exception $error) {
            report($error);
            $failed++;
        }
    }
    if ($failed > 0) {
        $this->error(sprintf('Vacation removal failed for %d entries.', $failed));
    }

    return 0;
})->purpose('Deactivate expired Postfix Admin vacation replies');
