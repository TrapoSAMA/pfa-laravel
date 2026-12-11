<?php

declare(strict_types=1);

namespace PostfixAdmin\Additions\ShadowImport;

use App\Support\Pfa\Config;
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

function domainName(string $value): string
{
    $domain = strtolower($value);
    if (! str_contains($domain, '.') || ! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new RuntimeException('Enter a valid fully qualified domain name.');
    }

    return $domain;
}

/**
 * An offline migration of existing password hashes. The source password is
 * unavailable, so this cannot provision mail encryption or other password hooks.
 */
function importShadow(InputInterface $input, OutputInterface $output): int
{
    $domain = domainName($input->getArgument('domain'));
    $file = @fopen($input->getArgument('file'), 'rb');
    if ($file === false) {
        throw new RuntimeException('Cannot open the shadow file.');
    }
    try {
        $db = database();
        $apply = $input->getOption('apply');
        if ($apply && (Config::read('mailbox_postpassword_script') || Config::read('mailbox_postcreation_script')
            || Config::has('mailbox_postcreation_hook') && Config::read('mailbox_postcreation_hook'))) {
            throw new RuntimeException('Shadow import requires an installation without mailbox creation or password hooks.');
        }
        $unsupported = 0;
        $count = $db->connection()->transaction(function () use ($db, $domain, $file, $apply, &$unsupported): int {
            $domainRow = $db->table('domain')->where('domain', $domain)->where('active', true)
                ->where('backupmx', false)->lockForUpdate()->first(['mailboxes']);
            if ($domainRow === null) {
                throw new RuntimeException('Create an active mailbox domain first.');
            }
            $existing = $db->table('mailbox')->where('domain', $domain)->count();
            $mailbox = new Mailbox(1, database: $db);
            $now = $db->connection()->raw('CURRENT_TIMESTAMP');
            $count = 0;
            $seen = [];
            while (($line = fgets($file)) !== false) {
                [$user, $hash] = array_pad(explode(':', rtrim($line, "\r\n"), 3), 2, '');
                if ($hash === '' || str_starts_with($hash, '!') || str_starts_with($hash, '*')) {
                    continue;
                }
                if (! preg_match('/^\$(?:1|2[abxy]|5|6)\$[.\/$=a-zA-Z0-9]+$/D', $hash) || strlen($hash) > 255) {
                    $unsupported++;

                    continue;
                }
                $user = strtolower($user);
                $address = "$user@$domain";
                if (isset($seen[$address]) || $db->table('mailbox')->where('username', $address)->exists()) {
                    continue;
                }
                if (! filter_var($address, FILTER_VALIDATE_EMAIL) || ! preg_match('/^[a-z0-9_][a-z0-9_.-]*$/D', $user)
                    || $mailbox->writeTargetErrors($address) !== []) {
                    throw new RuntimeException('A shadow account conflicts with the target domain or its address policy.');
                }
                $seen[$address] = true;
                $count++;
                if ($domainRow->mailboxes > 0 && $existing + $count > $domainRow->mailboxes) {
                    throw new RuntimeException('The import would exceed the domain mailbox limit.');
                }
                if (! $apply) {
                    continue;
                }
                $hook = Config::read('maildir_name_hook');
                $maildir = is_callable($hook) ? $hook($domain, $address) : null;
                $maildir = is_string($maildir) ? $maildir : (Config::bool('domain_path')
                    ? $domain.'/'.(Config::bool('domain_in_mailbox') ? $address : $user).'/'
                    : $address.'/');
                $db->table('mailbox')->insert([
                    'username' => $address, 'local_part' => $user, 'password' => $hash, 'name' => '',
                    'domain' => $domain, 'maildir' => $maildir, 'active' => true, 'quota' => 0,
                    'created' => $now, 'modified' => $now, 'password_expiry' => get_mailbox_password_expiry($domain),
                ]);
                $db->table('alias')->insert([
                    'address' => $address, 'goto' => $address, 'domain' => $domain,
                    'active' => true, 'created' => $now, 'modified' => $now,
                ]);
                db_log($domain, 'create_mailbox', $address);
            }
            if (! feof($file)) {
                throw new RuntimeException('Could not read the entire shadow file.');
            }

            return $count;
        });
        $output->writeln(($apply ? 'Imported' : 'Eligible for import:')." $count accounts.");
        if ($unsupported > 0) {
            $output->writeln("Skipped $unsupported accounts with unsupported password hashes.");
        }

        return (int) ($unsupported > 0);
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
$command->setDescription('Migrate existing crypt hashes from a selected shadow file.')
    ->addArgument('domain', InputArgument::REQUIRED)
    ->addArgument('file', InputArgument::REQUIRED, 'Path to a shadow file with the accounts to import.');
$operation = importShadow(...);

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
