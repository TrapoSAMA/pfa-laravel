<?php

declare(strict_types=1);

// Run the bundled Postfix Admin schema revisions in a separate PHP process.
if (PHP_SAPI !== 'cli' || count($argv) !== 1) {
    exit(1);
}

define('POSTFIXADMIN_CLI', 1);

try {
    $root = dirname(__DIR__);
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $app->make(App\Support\PostfixAdmin::class)->labels('en');

    $success = require __DIR__.'/pfa-schema.php';
    exit($success === true ? 0 : 1);
} catch (Throwable $error) {
    error_log('Postfix Admin schema upgrade failed ('.get_class($error).').');
    exit(1);
}
