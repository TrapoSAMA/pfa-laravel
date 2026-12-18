<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class VacationLauncherTest extends TestCase
{
    private function runCli(string $script, string ...$args): array
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/'.$script, ...$args], sys_get_temp_dir());

        return [$process->run(), $process->getOutput(), $process->getErrorOutput()];
    }

    public function test_existing_options_and_pipe_usage_errors_are_forwarded(): void
    {
        foreach ([['--version'], ['-f', 'sender@example.org', '--']] as $args) {
            $expected = $this->runCli('ADDITIONS/VIRTUAL_VACATION/vacation.php', ...$args);
            self::assertSame($args[0] === '--version' ? 0 : 64, $expected[0]);
            self::assertSame($expected, $this->runCli('scripts/vacation.php', ...$args));
        }
    }

    public function test_expiration_uses_the_cron_command_and_rejects_mixed_actions(): void
    {
        [$status, $output, $error] = $this->runCli('scripts/vacation.php', '--expire', '--help');
        self::assertSame(0, $status, $error);
        self::assertStringContainsString('pfa:vacation-expire', $output);
        self::assertStringContainsString('--dry-run', $output);
        self::assertSame(64, $this->runCli('scripts/vacation.php', '--expire', '--fix')[0]);
        self::assertSame(64, $this->runCli('scripts/vacation.php', '--expire', '-f', 'sender@example.org', '--', 'recipient@example.org')[0]);
    }
}
