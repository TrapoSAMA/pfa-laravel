<?php

declare(strict_types=1);

namespace PostfixAdmin\Additions\EveryoneAlias;

use App\Support\Pfa\Alias;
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

function everyone(InputInterface $input, OutputInterface $output): int
{
    $domain = domainName($input->getArgument('domain'));
    $target = strtolower($input->getArgument('target') ?? "everyone@$domain");
    if (! filter_var($target, FILTER_VALIDATE_EMAIL) || ! str_ends_with($target, "@$domain")) {
        throw new RuntimeException('The alias address must belong to the selected domain.');
    }
    $db = database();
    $mailboxes = $db->table('mailbox');
    if ((clone $mailboxes)->where('username', $target)->exists()) {
        throw new RuntimeException('The alias address is already a mailbox.');
    }
    $recipients = array_values(array_diff(
        $mailboxes->where('domain', $domain)->where('active', true)->orderBy('username')->pluck('username')->all(),
        array_map('strtolower', $input->getOption('ignore')),
    ));
    if ($recipients === []) {
        throw new RuntimeException('No active mailboxes match the selected domain and exclusions.');
    }
    $existing = $db->table('alias_base')->where('address', $target)->exists();
    $alias = new Alias((int) ! $existing, database: $db);
    $values = ['goto' => $recipients];
    if ($input->getOption('apply')) {
        saved($existing ? $alias->update($target, $values) : $alias->create($target, $values), $target, $output);
    } elseif ($alias->writeTargetErrors($target) !== []) {
        throw new RuntimeException('The alias address could not pass validation.');
    }
    $output->writeln($target.' -> '.implode(', ', $recipients), OutputInterface::OUTPUT_RAW);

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
$command->setDescription('Generate an alias for the active mailboxes of a domain.')
    ->addArgument('domain', InputArgument::REQUIRED)
    ->addArgument('target', InputArgument::OPTIONAL, 'Defaults to everyone@domain.')
    ->addOption('ignore', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exclude a mailbox address.');
$operation = everyone(...);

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
