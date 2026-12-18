#!/usr/bin/env php
<?php

declare(strict_types=1);

use PostfixAdmin\VirtualVacation\VacationCli;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
if (($argv[1] ?? null) === '--expire') {
    if (array_diff(array_slice($argv, 2), ['--dry-run', '--help', '-h'])) {
        fwrite(STDERR, "Usage: vacation.php --expire [--dry-run]\n");
        exit(64);
    }

    // Keep the existing cron entry point and its Laravel command as the sole expiration path.
    array_splice($argv, 1, 1);
    require $root.'/ADDITIONS/vacation-cron.php';
}

require_once $root.'/ADDITIONS/VIRTUAL_VACATION/vacation.php';

exit((new VacationCli(projectRoot: $root))->run($argv));
