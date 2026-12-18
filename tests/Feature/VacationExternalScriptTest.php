<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class VacationExternalScriptTest extends TestCase
{
    public function test_copied_script_resolves_configured_installation(): void
    {
        $files = new Filesystem;
        $dir = sys_get_temp_dir().'/vacation-'.bin2hex(random_bytes(8));
        $root = $dir.'/laravel';
        $source = dirname(__DIR__, 2);
        try {
            $files->makeDirectory($dir.'/opt/postfixadmin', 0700, true);
            $files->makeDirectory($root.'/pfa-config', 0700, true);
            $files->makeDirectory($root.'/app/Support/Pfa', 0700, true);
            copy($source.'/scripts/vacation.php', $dir.'/opt/postfixadmin/vacation.php');
            file_put_contents($root.'/pfa-config/config.inc.php', "<?php \$CONF = ['vacation_domain' => 'autoreply.example.org'];");
            touch($root.'/pfa-config/config.local.php');
            file_put_contents($root.'/app/Support/Pfa/PostfixCommand.php', <<<'PHP'
<?php
namespace App\Support\Pfa;
final class PostfixCommand {
    public static function run(array $command): string { return $command[1] === '-M' ? '' : '1'; }
}
PHP);
            copy($source.'/app/Support/Pfa/VacationPipe.php', $root.'/app/Support/Pfa/VacationPipe.php');
            $relative = '/app/Support/Pfa/Vacation.php';
            copy($source.$relative, $root.$relative);
            file_put_contents($root.'/app/Support/Pfa/VacationTransportMap.php', <<<'PHP'
<?php
namespace App\Support\Pfa;
final class VacationTransportMap {
    public function check(...$arguments): string { return 'fixture map loaded'; }
}
PHP);
            $run = function (string ...$args) use ($dir): string {
                $proc = new Process([PHP_BINARY, 'vacation.php', ...$args], $dir.'/opt/postfixadmin');
                $proc->run();
                $output = $proc->getOutput().$proc->getErrorOutput();
                self::assertStringNotContainsString('Fatal error', $output);
                self::assertStringNotContainsString('PHP Warning', $output);

                return $output;
            };
            $run('--version');
            $ini = $dir.'/vacation.ini';
            $legacy = "[postfixadmin]\nroot = \"$root\"\n; [reply_intervals]\n; once = 0";
            file_put_contents($ini, $legacy);
            self::assertStringContainsString('Missing [reply_intervals]', $run('--check', '--config', $ini));
            self::assertSame($legacy, file_get_contents($ini));
            self::assertStringContainsString('Added [reply_intervals]', $run('--fix', '--config', $ini));
            $fixed = file_get_contents($ini);
            self::assertStringStartsWith($legacy, $fixed);
            self::assertSame(['once' => '0', 'day' => '86400', 'week' => '604800'], parse_ini_file($ini, true, INI_SCANNER_RAW)['reply_intervals']);
            self::assertStringContainsString('0, 86400, 604800', $run('--fix', '--config', $ini));
            self::assertSame($fixed, file_get_contents($ini));
            file_put_contents($ini, $legacy."\n[reply_intervals]\nday = 1\n");
            self::assertStringContainsString('documented numeric equivalents', $run('--fix', '--config', $ini));
            self::assertSame($legacy."\n[reply_intervals]\nday = 1\n", file_get_contents($ini));
            file_put_contents($ini, "[postfixadmin]\nroot = \"$root\"\n[reply_intervals]\nonce = 0\n");
            $check = $run('--check', '--config', $ini);
            self::assertStringContainsString('fixture map loaded', $check);
            self::assertMatchesRegularExpression('/Vacation pipe\s+FAILED/', $check);
            self::assertMatchesRegularExpression('/Recipient limit\s+NOT TESTED/', $check);
            file_put_contents($ini, "[postfixadmin]\nroot = \"$dir/missing\"\n[reply_intervals]\nonce = 0\n");
            self::assertStringContainsString('fixture map loaded', $run('--check', '--config', $ini, '--postfixadmin-root', $root.'/pfa-config'));
            self::assertStringContainsString('Cannot load app/Support/Pfa/Vacation.php', $run('--check', '--config', $ini));
        } finally {
            $files->deleteDirectory($dir);
        }
    }
}
