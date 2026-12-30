<?php

declare(strict_types=1);
use App\Support\PostfixAdmin;
use App\Support\SchemaUpgrade;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
function printSchedulerEntry(): void
{
    echo <<<'CRON'
    Set up one scheduler entry at first install, even if all optional services are off.
    Enabled tasks are picked up automatically. Run as an unprivileged application user.
    Check your PHP-FPM pool user. As root, edit the matching user crontab (choose one):
      Rocky Linux / RHEL / AlmaLinux (usually apache): crontab -u apache -e
      Debian / Ubuntu (usually www-data):              crontab -u www-data -e
    For a custom account, substitute its name. Do not use root's crontab.
    Retire individual jobs first (see INSTALL.md). Add this entry once or update it if paths change:

    CRON;
    printf("* * * * * cd %s && %s artisan schedule:run >> /dev/null\n",
        str_replace('%', '\\%', escapeshellarg(dirname(__DIR__))),
        str_replace('%', '\\%', escapeshellarg(PHP_BINARY)));
}

if (($argv[1] ?? '') === '--print-cron') {
    printSchedulerEntry();
    exit(0);
}

chdir(dirname(__DIR__));
$step = 'Composer autoload';
try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $step = 'application encryption key';
    $app->make('encrypter');

    $step = 'compiled assets';
    $manifest = json_decode(file_get_contents('public/build/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach (['resources/css/postfixadmin.css', 'resources/js/postfixadmin-navigation.js', 'resources/js/postfixadmin-theme.js'] as $entry) {
        if (! isset($manifest[$entry]['file'])) {
            throw new RuntimeException('Missing manifest entry.');
        }
    }
    foreach ($manifest as $asset) {
        if (! isset($asset['file']) || ! is_readable('public/build/'.$asset['file'])) {
            throw new RuntimeException('Missing compiled asset.');
        }
    }

    $step = 'PostfixAdmin configuration and database schema';
    if (! config('postfixadmin.configured')) {
        throw new RuntimeException('PostfixAdmin is not configured.');
    }
    $backend = $app->make(PostfixAdmin::class);
    $current = $backend->schemaRevision();
    define('PFA_SCHEMA_TARGET_ONLY', true);
    $target = require __DIR__.'/pfa-schema.php';
    if (! is_int($target) || $target < 1 || $current === null || $current < 1) {
        throw new RuntimeException('Check the database setup.');
    }

    if ($current < $target) {
        printf("Database revision %d. Required revision %d. A database backup is recommended before upgrading.\n", $current, $target);
        $answer = '';
        if (stream_isatty(STDIN)) {
            fwrite(STDOUT, 'Apply pending database updates now? [y/N] ');
            $answer = strtolower(trim((string) fgets(STDIN)));
        }
        if (! in_array($answer, ['y', 'yes'], true)) {
            fwrite(STDERR, "Database upgrade pending. Run install.sh interactively, use /setup.php or run php scripts/pfa-upgrade.php.\n");
            exit(1);
        }
        $result = $app->make(SchemaUpgrade::class)->run(PHP_BINARY);
        if ($result === null) {
            fwrite(STDERR, "Schema maintenance is already running. Retry later.\n");
            exit(1);
        }
        if (! $result || $backend->schemaRevision() !== $target) {
            fwrite(STDERR, "Database upgrade failed. Check the application logs before retrying.\n");
            exit(1);
        }
        printf("Database upgraded to revision %d.\n", $target);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Check failed: $step (".get_class($error)."). Check configuration and application logs.\n");
    exit(1);
}

printf("PFA Laravel %s passed the installation checks on PHP %s.\n", config('postfixadmin.version'), PHP_VERSION);

printSchedulerEntry();
