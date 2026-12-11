<?php

declare(strict_types=1);

namespace PostfixAdmin\Additions\QueueByDomain;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

function domainName(string $value): string
{
    $domain = strtolower($value);
    if (! str_contains($domain, '.') || ! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new RuntimeException('Enter a valid fully qualified domain name.');
    }

    return $domain;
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

function mailQueue(InputInterface $input, OutputInterface $output): int
{
    $domain = $input->getOption('domain');
    $domain = $domain === null ? null : domainName($domain);
    $apply = $input->getOption('apply');
    if ($apply && $domain === null) {
        throw new RuntimeException('--apply requires --domain.');
    }
    $counts = $matches = [];
    $queue = process(['/usr/sbin/postqueue', '-j']);
    foreach (explode("\n", rtrim($queue, "\n")) as $line) {
        if ($line === '') {
            continue;
        }
        $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $id = $message['queue_id'] ?? '';
        $recipients = $message['recipients'] ?? null;
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9]+$/D', $id) || ! is_array($recipients)) {
            throw new RuntimeException('Unexpected Postfix queue data.');
        }
        $matching = 0;
        foreach ($recipients as $recipient) {
            $address = $recipient['address'] ?? '';
            $position = strrpos($address, '@');
            if ($position === false) {
                continue;
            }
            $destination = strtolower(substr($address, $position + 1));
            $counts[$destination] = ($counts[$destination] ?? 0) + 1;
            $matching += (int) ($destination === $domain);
        }
        if ($matching > 0 && ($matching === count($recipients) || $input->getOption('include-mixed'))) {
            $matches[$id] = $id;
        }
    }
    if ($domain === null || $input->getOption('list')) {
        arsort($counts);
        foreach ($counts as $destination => $count) {
            $output->writeln("$count $destination", OutputInterface::OUTPUT_RAW);
        }
        $output->writeln('Total queued recipients with a domain: '.array_sum($counts));
    }
    if ($apply && strtolower(trim(process(['/usr/sbin/postconf', '-h', 'enable_long_queue_ids']))) !== 'yes') {
        throw new RuntimeException('Enable long Postfix queue IDs before deleting by queue ID.');
    }
    foreach ($matches as $id) {
        $output->writeln($apply ? trim(process(['/usr/sbin/postsuper', '-d', $id])) ?: "Requested removal: $id" : "Would delete: $id", OutputInterface::OUTPUT_RAW);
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
$command->setDescription('List the Postfix queue or delete messages by recipient domain.')
    ->addOption('domain', 'd', InputOption::VALUE_REQUIRED, 'Exact envelope recipient domain.')
    ->addOption('list', 'l', InputOption::VALUE_NONE, 'Show counts by recipient domain.')
    ->addOption('include-mixed', null, InputOption::VALUE_NONE, 'Include messages with recipients outside the specified domain.');
$operation = mailQueue(...);

$command->setCode(static function (InputInterface $input, OutputInterface $output) use ($operation): int {
    try {
        return $operation($input, $output);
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
