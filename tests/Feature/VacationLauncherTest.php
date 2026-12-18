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

    public function test_launcher_handles_version_and_rejects_incomplete_pipe_arguments(): void
    {
        [$status, $version] = $this->runCli('scripts/vacation.php', '--version');
        self::assertSame(0, $status);
        self::assertNotEmpty(trim($version));
        [$status, , $error] = $this->runCli('scripts/vacation.php', '-f', 'sender@example.org', '--');
        self::assertSame(64, $status);
        self::assertStringContainsString('Vacation transport requires', $error);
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
