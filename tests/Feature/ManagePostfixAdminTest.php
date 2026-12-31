<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\DomainAliases;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\Fixtures\UsesDomainAliasDatabase;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ManagePostfixAdminTest extends TestCase
{
    use UsesDomainAliasDatabase;

    public function test_launchers_show_the_artisan_help_without_a_database(): void
    {
        foreach ([[PHP_BINARY, base_path('scripts/postfixadmin-cli.php')], [base_path('scripts/postfixadmin-cli')]] as $command) {
            $process = new Process([...$command, 'help'], sys_get_temp_dir());
            $process->mustRun();
            self::assertStringContainsString('pfa:manage', $process->getOutput());
            $process = new Process([...$command, '--no-interaction', 'help'], sys_get_temp_dir());
            $process->mustRun();
            self::assertStringContainsString('pfa:manage', $process->getOutput());
            self::assertStringContainsString('resetmfa', $process->getOutput());
        }
    }

    public function test_interactive_delete_requires_confirmation(): void
    {
        $this->prepareDomainAliasDatabase();
        db_insert('alias_domain', ['alias_domain' => 'source.test', 'target_domain' => 'target.test', 'description' => ''], throw_exceptions: true);
        $input = new ArgvInput(['artisan', 'pfa:manage', '--', 'aliasdomain', 'delete']);
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, "source.test\nn\n");
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput;
        self::assertSame(0, Artisan::handle($input, $output), $output->fetch());
        self::assertNotNull(app(DomainAliases::class)->find(['source.test', 'target.test'], 'source.test'));
    }

    public function test_artisan_uses_the_alias_service_and_rejects_unsupported_operations(): void
    {
        $this->prepareDomainAliasDatabase();
        $run = fn (string $task, array $args) => Artisan::call('pfa:manage', [
            'module' => 'aliasdomain', 'task' => $task, 'arguments' => $args,
        ]);

        foreach (['admin', 'mailbox', 'domain', 'alias', 'aliasdomain', 'fetchmail'] as $module) {
            self::assertSame(0, Artisan::call('pfa:manage', ['module' => $module, 'task' => 'help']));
            self::assertStringContainsString('view', Artisan::output());
        }
        self::assertSame(0, $run('add', ['help']));
        self::assertStringContainsString('--target-domain', Artisan::output());
        self::assertSame(0, $run('add', ['source.test', '--target-domain', 'target.test']), Artisan::output());
        self::assertSame(0, $run('view', ['source.test']));
        self::assertStringContainsString('target.test', Artisan::output());
        self::assertSame(0, $run('update', ['source.test', 'target-domain=other.test']), Artisan::output());
        self::assertSame(2, $run('resetmfa', ['source.test']));
        self::assertSame(2, $run('delete', ['source.test', 'unexpected']));
        self::assertSame(1, $run('update', ['source.test', '--unknown', 'secret']));
        self::assertStringNotContainsString('secret', Artisan::output());
        $service = app(DomainAliases::class);
        self::assertSame('other.test', $service->find(['source.test', 'other.test'], 'source.test')['target_domain']);
        self::assertSame(0, $run('delete', ['source.test']));
        self::assertNull($service->find(['source.test', 'other.test'], 'source.test'));
    }
}
