<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\Vacation;
use App\Support\Pfa\VacationMessageInspector;
use App\Support\Pfa\VacationRepository;
use App\Support\Pfa\VacationTransport;
use Illuminate\Filesystem\Filesystem;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

final class VacationTransportTest extends TestCase
{
    private const CONFIG = ['vacation_domain' => 'reply.example.org'];

    private const SENDER = 'sender@example.net';

    private const TARGET = 'user#example.org@reply.example.org';

    private const HEADERS = ['from' => self::SENDER, 'to' => 'user@example.org', 'subject' => 'Hello', 'message-id' => '<test@example.net>'];

    private function database(string $path = ':memory:'): PDO
    {
        $db = new PDO('sqlite:'.$path);
        $db->exec("CREATE TABLE vacation (email TEXT, subject TEXT, body TEXT, activefrom TEXT, activeuntil TEXT, interval_time INTEGER, active INTEGER);
            INSERT INTO vacation VALUES ('user@example.org', 'Away', 'Back soon', '2000-01-01', '2099-01-01', 86400, 1);
            CREATE TABLE alias_base (address TEXT, active INTEGER); CREATE TABLE alias_destination (address TEXT, destination TEXT);
            CREATE TABLE alias_domain (alias_domain TEXT, target_domain TEXT, active INTEGER);
            CREATE TABLE mailbox (username TEXT, name TEXT);
            CREATE TABLE vacation_notification (on_vacation TEXT, notified TEXT, notified_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(on_vacation, notified))");

        return $db;
    }

    public function test_delimiters_apply_to_the_local_part_only(): void
    {
        $inspector = new VacationMessageInspector;
        $domain = self::CONFIG['vacation_domain'];
        foreach (['user+tag.info', 'user.tag+info', 'user'] as $local) {
            $target = Vacation::aliasTarget($local.'@example.org', $domain);
            self::assertSame('user@example.org', $inspector->restoreVacationRecipient($target, $domain, '+.'));
        }
        self::assertSame('user.tag@example.org', $inspector->restoreVacationRecipient('user.tag#example.org@'.$domain, $domain));
    }

    public function test_only_the_mailbox_encoded_by_postfix_can_reply(): void
    {
        $db = $this->database();
        $db->exec("INSERT INTO vacation VALUES ('other@example.org','Away','Expired','2000-01-01','2001-01-01',86400,1);
            INSERT INTO alias_domain VALUES ('alias.org','example.org',1);
            INSERT INTO alias_base VALUES ('other@example.org',1),('@wild.org',1);
            INSERT INTO alias_destination VALUES ('other@example.org','other#example.org@reply.example.org'),
                ('other@example.org','user@example.org'),('@wild.org','user@example.org')");
        $transport = new VacationTransport(fn () => new VacationRepository($db, [], 'sqlite'));
        $inspector = new VacationMessageInspector;
        $headers = ['to' => 'other@example.org'] + self::HEADERS;
        $sent = [];
        $deliver = function ($from, $to) use (&$sent) {
            $sent[] = [$from, $to];
        };
        foreach (['other@example.org', 'user@alias.org', 'anything@wild.org'] as $address) {
            $target = Vacation::aliasTarget($address, self::CONFIG['vacation_domain']);
            $incoming = $inspector->inspectHeaders($headers, self::SENDER, $target, self::CONFIG);
            self::assertTrue($incoming->eligible, $incoming->reason);
            $transport->process($incoming, self::CONFIG, $deliver, fn () => null);
            self::assertSame([], $sent, $address);
        }
        self::assertSame(0, $db->query('SELECT COUNT(*) FROM vacation_notification')->fetchColumn());

        // Postfix delivers a separate copy for the forwarded mailbox with the original To header.
        $incoming = $inspector->inspectHeaders($headers, self::SENDER, self::TARGET, self::CONFIG);
        $transport->process($incoming, self::CONFIG, $deliver, fn () => null);
        self::assertSame([['user@example.org', self::SENDER]], $sent);
    }

    public function test_inactive_and_future_replies_need_no_routing_tables(): void
    {
        $db = $this->database();
        $db->exec('DROP TABLE alias_domain; DROP TABLE alias_base; DROP TABLE alias_destination');
        $repository = new VacationRepository($db, [], 'sqlite');
        $db->exec('UPDATE vacation SET active=0');
        self::assertNull($repository->findActiveVacation('user@example.org'));
        $db->exec("UPDATE vacation SET active=1, activefrom='2098-01-01'");
        self::assertNull($repository->findActiveVacation('user@example.org'));
        self::assertNull($repository->findActiveVacation('missing@example.org'));
    }

    public function test_mailbox_name_is_loaded_only_when_requested(): void
    {
        $incoming = (new VacationMessageInspector)->inspectHeaders(self::HEADERS, self::SENDER, self::TARGET, self::CONFIG);
        foreach ([false, true] as $enabled) {
            $db = $this->database();
            $db->exec($enabled ? "INSERT INTO mailbox VALUES ('user@example.org', 'Alice')" : 'DROP TABLE mailbox');
            $transport = new VacationTransport(fn () => new VacationRepository($db, [], 'sqlite'));
            $reply = null;
            $transport->process($incoming, self::CONFIG + ['reply_account_name' => $enabled], function ($from, $to, $message) use (&$reply) {
                $reply = $message;
            }, fn () => null);
            self::assertStringContainsString($enabled ? 'From: Alice <user@example.org>' : 'From: user@example.org', $reply);
        }
    }

    public function test_automatic_messages_never_open_the_database(): void
    {
        $incoming = (new VacationMessageInspector)->inspectHeaders(self::HEADERS + ['auto-submitted' => 'auto-replied'], self::SENDER, self::TARGET, self::CONFIG);
        self::assertFalse($incoming->eligible);
        $transport = new VacationTransport(fn () => self::fail('Unexpected database access'));
        $transport->process($incoming, self::CONFIG, fn () => self::fail('Unexpected reply'), fn () => null);
    }

    public function test_reply_preserves_utf8_and_dates_over_seven_bit_smtp(): void
    {
        $db = $this->database();
        $text = str_repeat("Citt\u{00e0} = ma\u{00f1}ana \u{65e5}\u{1f600} ", 8);
        $db->prepare('UPDATE vacation SET body = ?')->execute([$text."\n.<%From_Date>\r<%Until_Date>"]);
        $incoming = (new VacationMessageInspector)->inspectHeaders(self::HEADERS, self::SENDER, self::TARGET, self::CONFIG);
        $transport = new VacationTransport(fn () => new VacationRepository($db, [], 'sqlite'));
        $reply = null;
        $transport->process($incoming, self::CONFIG, function ($from, $to, $message) use (&$reply) {
            $reply = $message;
        }, fn () => null);

        self::assertNotNull($reply);
        [$headers, $body] = explode("\r\n\r\n", $reply, 2);
        self::assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $headers);
        self::assertStringContainsString('Content-Transfer-Encoding: quoted-printable', $headers);
        self::assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $body);
        self::assertLessThanOrEqual(76, max(array_map('strlen', explode("\r\n", $body))));
        self::assertSame($text."\r\n.2000-01-01\r\n2099-01-01\r\n", quoted_printable_decode($body));
    }

    public function test_failure_releases_claim_and_success_suppresses_duplicates(): void
    {
        $incoming = (new VacationMessageInspector)->inspectHeaders(self::HEADERS, self::SENDER, self::TARGET, self::CONFIG);
        self::assertTrue($incoming->eligible, $incoming->reason);
        self::assertSame('user@example.org', $incoming->envelopeRecipient);
        $db = $this->database();
        $transport = new VacationTransport(fn () => new VacationRepository($db, [], 'sqlite'));
        $log = fn () => null;
        try {
            $transport->process($incoming, self::CONFIG, fn () => throw new RuntimeException('SMTP failed'), $log);
            self::fail('Expected delivery exception');
        } catch (RuntimeException $error) {
            self::assertSame('SMTP failed', $error->getMessage());
        }
        self::assertSame(0, $db->query('SELECT COUNT(*) FROM vacation_notification')->fetchColumn());
        $transport->process($incoming, self::CONFIG, function ($from, $to, $message) {
            self::assertSame('user@example.org', $from);
            self::assertSame(self::SENDER, $to);
            self::assertStringContainsString('Auto-Submitted: auto-replied', $message);
            self::assertStringContainsString('Back soon', $message);
        }, $log);
        $transport->process($incoming, self::CONFIG, fn () => self::fail('Duplicate delivery'), $log);
        self::assertSame(1, $db->query('SELECT COUNT(*) FROM vacation_notification')->fetchColumn());
    }

    public function test_external_and_project_scripts_load_the_same_services_without_sending_mail(): void
    {
        if (! extension_loaded('mailparse')) {
            self::markTestSkipped('MIME stream inspection requires mailparse');
        }
        $source = dirname(__DIR__, 2);
        $files = new Filesystem;
        $dir = sys_get_temp_dir().'/pfa-reply-'.bin2hex(random_bytes(8));
        try {
            $files->makeDirectory($dir.'/pfa-config', 0700, true);
            $files->makeDirectory($dir.'/app/Support/Pfa', 0700, true);
            copy($source.'/app/Support/Pfa/functions.inc.php', $dir.'/app/Support/Pfa/functions.inc.php');
            foreach (glob($source.'/app/Support/Pfa/Vacation*.php') as $service) {
                copy($service, $dir.'/app/Support/Pfa/'.basename($service));
            }
            copy($source.'/scripts/vacation.php', $dir.'/vacation.php');
            $db = $this->database($dir.'/test.db');
            $config = self::CONFIG + ['vacation_config' => $dir.'/vacation.ini', 'database_type' => 'sqlite', 'database_name' => $dir.'/test.db'];
            file_put_contents($dir.'/pfa-config/config.inc.php', '<?php $CONF = '.var_export($config, true).';');
            touch($dir.'/pfa-config/config.local.php');
            file_put_contents($dir.'/vacation.ini', "[postfixadmin]\nroot = \"$dir\"\n[message]\nrecipient_delimiter = +.\n");
            $this->writeIsolatedLauncher($dir);
            foreach ([$dir.'/vacation.php', $source.'/scripts/vacation.php', $dir.'/isolated.php'] as $script) {
                $options = $script === $dir.'/isolated.php' ? [] : ['--config', $dir.'/vacation.ini'];
                $db->exec('DELETE FROM vacation_notification');
                $process = new Process([PHP_BINARY, $script, ...$options, '-t', 'yes', '-f', self::SENDER, '--', 'user.tag#example.org@reply.example.org'], $dir, ['POSTFIXADMIN_ROOT' => false]);
                $process->setInput("From: sender@example.net\r\nTo: user@example.org\r\nMessage-ID: <test@example.net>\r\nSubject: Hello\r\n\r\nHello\r\n");
                self::assertSame(0, $process->run(), $process->getErrorOutput());
                self::assertStringContainsString('Back soon', $process->getOutput());
                self::assertSame(1, $db->query('SELECT COUNT(*) FROM vacation_notification')->fetchColumn());
            }
        } finally {
            $files->deleteDirectory($dir);
        }
    }

    public function test_laravel_message_bootstrap_preserves_configuration_and_supports_full_mode(): void
    {
        if (! extension_loaded('mailparse') || DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Requires mailparse and Unix symlinks');
        }
        $source = dirname(__DIR__, 2);
        $dir = sys_get_temp_dir().'/pfa-vacation-boot-'.bin2hex(random_bytes(8));
        $files = new Filesystem;
        try {
            foreach (['bootstrap/cache', 'pfa-config', 'storage/logs', 'storage/framework/views', 'scripts'] as $path) {
                $files->makeDirectory("$dir/$path", 0700, true);
            }
            foreach (['app', 'vendor', 'config', 'routes', 'resources', 'lang', 'public'] as $path) {
                symlink("$source/$path", "$dir/$path");
            }
            foreach (['bootstrap/app.php', 'bootstrap/providers.php', 'scripts/vacation.php', 'pfa-config/config.inc.php'] as $path) {
                copy("$source/$path", "$dir/$path");
            }
            file_put_contents($dir.'/.env', "PFA_TEST_VACATION_DOMAIN=reply.example.org\n");
            file_put_contents($dir.'/pfa-config/config.local.php', <<<'PHP'
<?php
$CONF['configured'] = true;
$CONF['database_type'] = 'sqlite';
$CONF['database_name'] = base_path('mail.db');
$CONF['database_tables'] = ['mailbox' => 'users'];
$CONF['vacation_domain'] = env('PFA_TEST_VACATION_DOMAIN');
$CONF['recipient_delimiter'] = '+.';
if (!config('postfixadmin.package_version') || !class_exists('Config')) {
    throw new RuntimeException('Missing configuration context');
}
file_put_contents(base_path('boot-state'), app()->isBooted() ? 'full' : 'light');
PHP);
            $db = $this->database($dir.'/mail.db');
            $db->exec("ALTER TABLE mailbox RENAME TO users; INSERT INTO users VALUES ('user@example.org', 'Alice')");
            $ini = $dir.'/vacation.ini';
            $cmd = [PHP_BINARY, $dir.'/scripts/vacation.php', '--config', $ini, '-t', 'yes', '-f', self::SENDER, '--', 'user.tag#example.org@reply.example.org'];
            $message = "From: sender@example.net\r\nTo: user@example.org\r\nSubject: Hello\r\nMessage-ID: <test@example.net>\r\n\r\nHello\r\n";
            $replies = [];
            foreach (['default', 'light', 'full', 'invalid'] as $mode) {
                $db->exec('DELETE FROM vacation_notification');
                $setting = $mode === 'default' ? '' : "bootstrap = $mode\n";
                file_put_contents($ini, "[postfixadmin]\nroot = \"$dir\"\n".$setting."[smtp]\nserver = localhost\n[reply]\naccount_name = true\n[logging]\nsyslog = false\n");
                $process = new Process($cmd, $dir, ['POSTFIXADMIN_ROOT' => false, 'PFA_TEST_VACATION_DOMAIN' => false, 'APP_CONFIG_CACHE' => false]);
                $process->setInput($message);
                if ($mode === 'invalid') {
                    self::assertSame(78, $process->run());
                    self::assertStringContainsString('bootstrap', $process->getErrorOutput());

                    continue;
                }
                self::assertSame(0, $process->run(), $process->getErrorOutput());
                self::assertSame($mode === 'full' ? 'full' : 'light', file_get_contents($dir.'/boot-state'));
                self::assertStringContainsString('From: Alice <user@example.org>', $process->getOutput());
                $replies[] = $process->getOutput();
            }
            self::assertCount(1, array_unique($replies));
        } finally {
            $files->deleteDirectory($dir);
        }
    }

    public function test_copied_launcher_preserves_postfix_exit_codes_without_composer(): void
    {
        $source = dirname(__DIR__, 2);
        $dir = sys_get_temp_dir().'/vacation-status-'.bin2hex(random_bytes(8));
        $files = new Filesystem;
        try {
            $files->makeDirectory($dir.'/pfa-config', 0700, true);
            $support = $dir.'/app/Support/Pfa';
            $files->makeDirectory($support, 0700, true);
            copy($source.'/scripts/vacation.php', $dir.'/vacation.php');
            foreach (['VacationException', 'VacationMessageInspectionResult'] as $name) {
                copy($source."/app/Support/Pfa/$name.php", "$support/$name.php");
            }
            file_put_contents($dir.'/pfa-config/config.inc.php', '<?php $CONF = '.var_export(self::CONFIG, true).';');
            touch($dir.'/pfa-config/config.local.php');
            file_put_contents($dir.'/vacation.ini', "[postfixadmin]\nroot = \"$dir\"\n");
            $command = [PHP_BINARY, $dir.'/vacation.php', '--config', $dir.'/vacation.ini', '--inspect-message', '-', '-f', self::SENDER, '--', self::TARGET];
            $missing = new Process($command, $dir);
            self::assertSame(78, $missing->run());
            self::assertStringContainsString('VacationMessageInspector.php', $missing->getErrorOutput());

            // Simulate parser failures deterministically, independently of the mailparse version.
            file_put_contents($support.'/VacationMessageInspector.php', <<<'PHP'
<?php
namespace App\Support\Pfa;

final class VacationMessageInspector
{
    public function inspectStream($stream): never
    {
        throw match (trim(stream_get_contents($stream))) {
            'data' => VacationException::messageData('bad headers'),
            'configuration' => VacationException::configuration('bad configuration'),
            default => new \RuntimeException('temporary failure', 65),
        };
    }
}
PHP);
            foreach (['data' => 65, 'configuration' => 78, 'temporary' => 75] as $input => $status) {
                $process = new Process($command, $dir);
                $process->setInput($input);
                self::assertSame($status, $process->run(), $process->getErrorOutput());
            }
        } finally {
            $files->deleteDirectory($dir);
        }
    }

    private function writeIsolatedLauncher(string $dir): void
    {
        // Keep the host's /etc configuration out of these cases.
        file_put_contents($dir.'/isolated.php', <<<'PHP'
<?php
require __DIR__.'/vacation.php';
$cli = new PostfixAdmin\VirtualVacation\VacationCli(projectRoot: __DIR__, configPaths: []);
exit($cli->run($argv));
PHP);
    }

    public function test_required_ini_precedence_and_explicit_missing_file(): void
    {
        $dir = sys_get_temp_dir().'/pfa-config-'.bin2hex(random_bytes(8));
        $files = new Filesystem;
        try {
            $files->makeDirectory($dir.'/pfa-config', 0700, true);
            copy(dirname(__DIR__, 2).'/scripts/vacation.php', $dir.'/vacation.php');
            $this->writeIsolatedLauncher($dir);
            touch($dir.'/pfa-config/config.local.php');
            $config = self::CONFIG + ['vacation_config' => $dir.'/custom.ini'];
            file_put_contents($dir.'/pfa-config/config.inc.php', '<?php $CONF = '.var_export($config, true).';');
            $run = function (string ...$args) use ($dir): Process {
                $process = new Process([PHP_BINARY, $dir.'/isolated.php', ...$args], $dir, ['POSTFIXADMIN_ROOT' => false]);
                $process->run();

                return $process;
            };
            $result = $run('--show-config-path');
            self::assertSame(0, $result->getExitCode(), $result->getErrorOutput());
            self::assertStringContainsString('Missing vacation.ini', $result->getOutput());
            $ini = "[postfixadmin]\nroot = \"$dir\"\n[smtp]\nserver = localhost\n";
            file_put_contents($dir.'/custom.ini', $ini);
            self::assertSame($dir.'/custom.ini', trim($run('--show-config-path')->getOutput()));
            file_put_contents($dir.'/override.ini', $ini);
            self::assertSame($dir.'/override.ini', trim($run('--show-config-path', '--config', $dir.'/override.ini')->getOutput()));
            $missing = $run('--check', '--config', $dir.'/missing.ini');
            self::assertSame(78, $missing->getExitCode());
            self::assertStringContainsString('missing.ini', $missing->getErrorOutput());
        } finally {
            $files->deleteDirectory($dir);
        }
    }
}
