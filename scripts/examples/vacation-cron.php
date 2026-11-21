#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';

exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput([
    $argv[0], 'pfa:vacation-expire', ...array_slice($argv, 1),
])));
