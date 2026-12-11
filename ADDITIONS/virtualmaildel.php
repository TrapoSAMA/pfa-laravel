<?php

declare(strict_types=1);

namespace PostfixAdmin\Additions\VirtualMailDelete;

use App\Support\Pfa\Config;
use App\Support\PostfixAdmin;
use App\Support\PostfixAdminDatabase;
use FilesystemIterator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

function database(): PostfixAdminDatabase
{
    define('POSTFIXADMIN_CLI', 1);
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $backend = $app->make(PostfixAdmin::class);
    if (! $backend->hasSupportedSchema()) {
        throw new RuntimeException('The PostfixAdmin schema is unsupported.');
    }
    $backend->labels('en');

    return $app->make(PostfixAdminDatabase::class);
}

function process(array $command): string
{
    $process = new Process($command);
    $process->setTimeout(null);
    if ($process->run() !== 0) {
        throw new RuntimeException(basename($command[0]).' failed: '.trim($process->getErrorOutput()));
    }

    return $process->getOutput();
}

/** @return iterable<string> */
function directories(string $root): iterable
{
    foreach (new FilesystemIterator($root) as $entry) {
        if (! str_starts_with($entry->getFilename(), '.') && ! $entry->isLink() && $entry->isDir()) {
            yield $entry->getFilename();
        }
    }
}

function maildirExists(string $path): bool
{
    foreach (['cur', 'new', 'tmp'] as $child) {
        if (is_link("$path/$child") || ! is_dir("$path/$child")) {
            return false;
        }
    }

    return true;
}

function archiveMaildir(string $root, string $relative, string $archiveRoot): void
{
    $temporary = tempnam($archiveRoot, '.maildir-');
    if ($temporary === false) {
        throw new RuntimeException('Cannot create an archive in the requested directory.');
    }
    try {
        if (dirname($temporary) !== $archiveRoot) {
            throw new RuntimeException('Cannot create an archive in the requested directory.');
        }
        process(['/usr/bin/tar', '-czf', $temporary, '-C', $root, '--', $relative]);
        $archive = $archiveRoot.'/'.str_replace('/', '-', $relative).'-'.basename($temporary).'.tgz';
        if (! link($temporary, $archive)) {
            throw new RuntimeException('Cannot publish the Maildir archive.');
        }
    } finally {
        unlink($temporary);
    }
}

function cleanup(InputInterface $input, OutputInterface $output): int
{
    $root = realpath($input->getArgument('root'));
    if ($root === false || ! is_dir($root) || dirname($root) === $root) {
        throw new RuntimeException('Specify the dedicated virtual Maildir root.');
    }
    $db = database();
    $apply = $input->getOption('apply');
    $layout = $input->getOption('layout') ?? (Config::bool('domain_path') ? 'domain' : 'flat');
    if (! in_array($layout, ['domain', 'flat'], true)) {
        throw new RuntimeException('Supported layouts are domain and flat.');
    }
    $archiveRoot = null;
    $archive = $input->getOption('archive');
    if ($archive !== null) {
        $archiveRoot = realpath($archive);
        if ($archiveRoot === false || ! is_dir($archiveRoot) || ! is_writable($archiveRoot)
            || $archiveRoot === $root || str_starts_with($archiveRoot, $root.'/')) {
            throw new RuntimeException('The archive directory must exist, be writable and be outside the Maildir root.');
        }
    }
    $filesystem = new Filesystem;
    $mailboxes = $db->table('mailbox');
    // Accept both stored trailing-slash conventions, but only clean up a
    // tree we can identify against at least one registered Maildir.
    $registered = [];
    foreach ($mailboxes->pluck('maildir') as $path) {
        if (! is_string($path) || ! preg_match($layout === 'domain' ? '~^[^/.][^/]*/[^/.][^/]*/?$~D' : '~^[^/.][^/]*/?$~D', $path)) {
            throw new RuntimeException('Stored Maildir paths differ from the selected layout.');
        }
        $registered[rtrim($path, '/')] = true;
    }
    $verified = false;
    foreach ($registered as $relative => $_) {
        $path = $root.'/'.$relative;
        if (! is_link($path) && ($layout !== 'domain' || ! is_link(dirname($path))) && maildirExists($path)) {
            $verified = true;
            break;
        }
    }
    if (! $verified && $apply) {
        throw new RuntimeException('No registered Maildir matches this root and layout.');
    }

    foreach (directories($root) as $directory) {
        $top = "$root/$directory";
        $candidates = $layout === 'domain' ? directories($top) : [$directory];
        foreach ($candidates as $name) {
            $relative = $layout === 'domain' ? "$directory/$name" : $name;
            $path = "$root/$relative";
            if (isset($registered[$relative]) || ! maildirExists($path)) {
                continue;
            }
            if ($apply) {
                if ($archiveRoot !== null) {
                    archiveMaildir($root, $relative, $archiveRoot);
                }
                if ((clone $mailboxes)->whereIn('maildir', [$relative, "$relative/"])->exists()) {
                    continue;
                }
                if (realpath($path) !== $path) {
                    throw new RuntimeException('A Maildir path changed during cleanup.');
                }
                $filesystem->deleteDirectory($path);
                clearstatcache(true, $path);
                if (file_exists($path)) {
                    throw new RuntimeException('Could not fully delete the orphan Maildir.');
                }
            }
            $output->writeln(($apply ? 'Deleted: ' : 'Would delete: ').$path, OutputInterface::OUTPUT_RAW);
            $sieve = "$root/.sieve/$relative";
            if ($layout === 'domain' && realpath($sieve) === $sieve && is_dir($sieve)) {
                if ($apply) {
                    if ($archiveRoot !== null) {
                        archiveMaildir($root, ".sieve/$relative", $archiveRoot);
                    }
                    $filesystem->deleteDirectory($sieve);
                    clearstatcache(true, $sieve);
                    if (file_exists($sieve)) {
                        throw new RuntimeException('Could not fully delete the orphan Sieve directory.');
                    }
                }
                $output->writeln(($apply ? 'Deleted: ' : 'Would delete: ').$sieve, OutputInterface::OUTPUT_RAW);
            }
        }
    }

    return 0;
}

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$script = basename($argv[0], '.php');
$autoload = dirname(__DIR__).'/vendor/autoload.php';
if (! is_readable($autoload)) {
    fwrite(STDERR, "Install the project's Composer dependencies first.\n");
    exit(1);
}

require $autoload;

$command = new Command($script);
$command->addOption('apply', null, InputOption::VALUE_NONE, 'Perform the changes shown in the preview.');
$command->setDescription('Find and optionally delete orphaned Maildirs.')
    ->addArgument('root', InputArgument::REQUIRED, 'Dedicated Maildir root.')
    ->addOption('layout', null, InputOption::VALUE_REQUIRED, 'domain or flat. Defaults to the configured domain_path.')
    ->addOption('archive', null, InputOption::VALUE_REQUIRED, 'Existing directory for compressed backups.');
$operation = cleanup(...);

$command->setCode(static function (InputInterface $input, OutputInterface $output) use ($operation): int {
    try {
        return $operation($input, $output);
    } catch (QueryException) {
        $message = 'PostfixAdmin database operation failed.';
    } catch (RuntimeException $error) {
        $message = get_class($error) === RuntimeException::class ? $error->getMessage() : 'Maintenance operation failed.';
    } catch (Throwable) {
        $message = 'Maintenance operation failed. Check the project configuration and dependencies.';
    }
    $output->writeln($message, OutputInterface::OUTPUT_RAW);

    return Command::FAILURE;
});

$application = new Application;
$application->addCommand($command);
$application->setDefaultCommand($script, true);
exit($application->run());
