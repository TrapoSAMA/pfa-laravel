#!/usr/bin/env php
<?php

declare(strict_types=1);

use Symfony\Component\Console\Input\ArgvInput;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';

// Keep custom fields separate from Artisan's own options.
exit($app->handleCommand(new ArgvInput([$argv[0], 'pfa:manage', '--', ...array_slice($argv, 1)])));
