<?php

declare(strict_types=1);

namespace PostfixAdmin\Additions\CsvImport;

use App\Support\Pfa\Domain;
use App\Support\Pfa\Mailbox;
use App\Support\PostfixAdmin;
use App\Support\PostfixAdminDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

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

/** @param array{saved: bool, errors: array, messages: array} $result */
function saved(array $result, string $label, OutputInterface $output): void
{
    if (! $result['saved']) {
        throw new RuntimeException("$label failed validation or could not be saved.");
    }
    if ($result['errors'] !== []) {
        $output->writeln("$label saved with hook or delivery warnings. Check the application and service logs.", OutputInterface::OUTPUT_RAW);
    }
}

function domainName(string $value): string
{
    $domain = strtolower($value);
    if (! str_contains($domain, '.') || ! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new RuntimeException('Enter a valid fully qualified domain name.');
    }

    return $domain;
}

function importCsv(InputInterface $input, OutputInterface $output): int
{
    $path = $input->getArgument('file');
    $file = @fopen($path, 'rb');
    if ($file === false) {
        throw new RuntimeException('Cannot open the CSV file.');
    }
    if ($input->getOption('apply') && $input->getOption('test')) {
        throw new RuntimeException('Choose either --apply or --test.');
    }
    $apply = $input->getOption('apply');
    $quota = $input->getOption('quota');
    if (filter_var($quota, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
        throw new RuntimeException('Quota must be a non-negative integer in MB.');
    }
    try {
        $header = fgetcsv($file, escape: '');
        if ($header === false) {
            throw new RuntimeException('The CSV file is empty.');
        }
        $columns = array_map(static fn (?string $name): string => strtolower(trim($name ?? '', " \t\xEF\xBB\xBF")), $header);
        if (count(array_unique($columns)) !== count($columns) || array_diff(['user', 'password', 'domain'], $columns) !== []) {
            throw new RuntimeException('The CSV header must contain unique user, password and domain columns.');
        }
        $db = database();
        $domains = [];
        $seen = [];
        $failed = false;
        for ($record = 2; ($row = fgetcsv($file, escape: '')) !== false; $record++) {
            if ($row === [null]) {
                continue;
            }
            try {
                if (count($row) !== count($columns)) {
                    throw new RuntimeException('Column count differs from the header.');
                }
                $entry = array_combine($columns, $row);
                $domain = domainName(trim($entry['domain']));
                $address = strtolower(trim($entry['user'])).'@'.$domain;
                if (! filter_var($address, FILTER_VALIDATE_EMAIL) || substr_count($address, '@') !== 1 || $entry['password'] === '') {
                    throw new RuntimeException('Invalid mailbox address or empty password.');
                }
                if (isset($seen[$address])) {
                    throw new RuntimeException('Duplicate mailbox in the CSV.');
                }
                $seen[$address] = true;
                if ($db->table('mailbox')->where('username', $address)->exists()) {
                    $output->writeln("Already exists: $address", OutputInterface::OUTPUT_RAW);

                    continue;
                }
                $mailboxValues = ['password' => $entry['password'], 'password2' => $entry['password'],
                    'name' => $entry['name'] ?? '', 'quota' => (int) $quota, 'welcome_mail' => false];
                if (! array_key_exists($domain, $domains)) {
                    $exists = $db->table('domain')->where('domain', $domain)->exists();
                    if (! $exists) {
                        $operation = new Domain(1, database: $db);
                        $values = ['default_aliases' => $input->getOption('defaultaliases')];
                        if ($apply) {
                            saved($operation->create($domain, $values), $domain, $output);
                        } elseif ($operation->writeTargetErrors($domain) !== []) {
                            throw new RuntimeException('The domain could not pass validation.');
                        }
                        $output->writeln(($apply ? 'Created domain: ' : 'Would create domain: ').$domain, OutputInterface::OUTPUT_RAW);
                    }
                    $domains[$domain] = $exists || $apply;
                }
                if ($apply) {
                    saved((new Mailbox(1, database: $db))->create($address, $mailboxValues), $address, $output);
                } elseif ($domains[$domain]) {
                    $mailbox = new Mailbox(1, database: $db);
                    if ($mailbox->writeTargetErrors($address) !== [] || $mailbox->writeInputErrors($address, $mailboxValues) !== []) {
                        throw new RuntimeException('The mailbox could not pass validation.');
                    }
                } elseif (validate_password($entry['password']) !== []) {
                    throw new RuntimeException('The password does not meet policy.');
                }
                $output->writeln(($apply ? 'Created mailbox: ' : 'Would create mailbox: ').$address, OutputInterface::OUTPUT_RAW);
            } catch (RuntimeException $error) {
                $message = get_class($error) === RuntimeException::class ? ' '.$error->getMessage() : '';
                $output->writeln("CSV record $record failed.".$message, OutputInterface::OUTPUT_RAW);
                $failed = true;
            }
        }

        if (! feof($file)) {
            throw new RuntimeException('Could not read the entire CSV file.');
        }

        return (int) $failed;
    } finally {
        fclose($file);
    }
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
$command->setDescription('Import domains and mailboxes from a CSV file.')
    ->addArgument('file', InputArgument::REQUIRED)
    ->addOption('quota', null, InputOption::VALUE_REQUIRED, 'Quota in MB.', '0')
    ->addOption('defaultaliases', 'A', InputOption::VALUE_NONE, 'Create configured default aliases for new domains.')
    ->addOption('test', 't', InputOption::VALUE_NONE, 'Preview without making changes.');
$operation = importCsv(...);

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
