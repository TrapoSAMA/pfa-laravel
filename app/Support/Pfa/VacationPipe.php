<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Closure;
use RuntimeException;

/** Check the Vacation pipe and optionally install a missing service. Never execute the command supplied by master.cf. */
final class VacationPipe
{
    public function __construct(private readonly ?Closure $runner = null) {}

    private function postconf(string $option, string $key): string
    {
        $command = ['postconf', $option, $key];

        return $this->runner ? ($this->runner)($command) : PostfixCommand::run($command);
    }

    public function recipientLimit(): string
    {
        $parameter = 'vacation_destination_recipient_limit';
        $value = $this->postconf('-xh', $parameter);
        if ($value === '') {
            $parameter = 'default_destination_recipient_limit';
            $value = $this->postconf('-xh', $parameter);
        }
        if ($value !== '1') {
            throw new RuntimeException("Set vacation_destination_recipient_limit = 1 in main.cf (current $parameter: $value)");
        }

        return "$parameter = 1";
    }

    /** @return array{detail:string,warning:?string} */
    public function service(?string $ini, string $configRoot, bool $fix = false, ?string $pipeUser = null): array
    {
        $entry = $this->postconf('-M', 'vacation/unix');
        if ($entry !== '') {
            if (preg_match('~/vacation\.pl\s~', $entry)) {
                throw new RuntimeException('Legacy Perl pipe detected. Review PHP settings and run the project launcher with --fix to migrate.');
            }

            return $this->validate($entry, $ini, $configRoot);
        }
        if (! $fix) {
            throw new RuntimeException('Define vacation unix in master.cf using the pipe transport or run --fix');
        }
        if (! function_exists('posix_getpwnam')) {
            throw new RuntimeException('Enable PHP POSIX to verify the Vacation pipe account');
        }
        $pipeUser ??= posix_getpwnam('vacation') ? 'vacation' : 'vmail';
        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D', $pipeUser) || ! posix_getpwnam($pipeUser)) {
            throw new RuntimeException('Select an existing unprivileged service account with --fix --pipe-user NAME');
        }
        $project = basename($configRoot) === 'pfa-config' ? dirname($configRoot) : $configRoot;
        $candidate = "vacation unix - n n - - pipe flags=Rq user=$pipeUser argv=".$this->launcher($project, $configRoot, $ini);
        $checked = $this->validate($candidate, $ini, $configRoot);
        if ($checked['warning'] !== null) {
            throw new RuntimeException($checked['warning'].' Service not created.');
        }
        if ($this->postconf('-M', 'vacation/unix') !== '') {
            throw new RuntimeException('Vacation service changed during validation. Run --check again.');
        }
        $this->writeService($candidate);
        $checked['detail'] = 'Created and verified vacation/unix in master.cf: '.$checked['detail'].'. Reload Postfix after successful checks.';

        return $checked;
    }

    private function launcher(string $project, string $configRoot, ?string $ini): string
    {
        $script = $project.'/scripts/vacation.php';
        foreach ([PHP_BINARY, $script, $ini, $configRoot] as $path) {
            if ($path !== null && ! preg_match('~^/[A-Za-z0-9_./+-]+$~D', $path)) {
                throw new RuntimeException('Use simple absolute paths for automatic Vacation pipe setup');
            }
        }

        return PHP_BINARY." $script"
            .($ini === null ? '' : " --config $ini")
            ." --postfixadmin-root $configRoot".' -f ${sender} -- ${recipient}';
    }

    /** @return array{entry:string, candidate:string, source:string, target:string, backup:?string, fingerprint:string}|null */
    public function migration(?string $ini, string $configRoot): ?array
    {
        $entry = $this->postconf('-M', 'vacation/unix');
        $pattern = '~^(.+?\sargv=)(?:(/[A-Za-z0-9_./+-]*/(?:perl|php(?:-?\d+(?:\.\d+)*)?))\s+)?(/[A-Za-z0-9_./+-]*/vacation\.(?:php|pl))\s+(.+)$~D';
        if (! preg_match($pattern, trim($entry), $match)) {
            return null;
        }
        [, $prefix, $interpreter, $source, $arguments] = $match;
        $project = basename($configRoot) === 'pfa-config' ? dirname($configRoot) : $configRoot;
        $target = $project.'/scripts/vacation.php';
        if ($source === $target || ! is_file($source) || ! is_file($target)) {
            return null;
        }
        if (str_ends_with($source, '.pl') && $interpreter !== '' && basename($interpreter) !== 'perl') {
            throw new RuntimeException('Review the legacy Perl interpreter manually.');
        }
        if (str_ends_with($source, '.php') && is_link($source) && realpath($source) !== realpath($target)) {
            throw new RuntimeException("Existing symlink at $source has another target. Review manually.");
        }
        $this->arguments(preg_split('/\s+/', $arguments), $ini, $configRoot);
        $candidate = $prefix.$this->launcher($project, $configRoot, $ini);
        $backup = null;
        if (str_ends_with($source, '.php') && realpath($source) !== realpath($target) && realpath($source) !== realpath($project.'/ADDITIONS/VIRTUAL_VACATION/vacation.php')) {
            $backup = $source.'.pre-pfa';
        }
        $fingerprint = $backup === null ? '' : hash_file('sha256', $source);
        if ($fingerprint === false) {
            throw new RuntimeException("Cannot inspect $source");
        }

        return compact('entry', 'candidate', 'source', 'target', 'backup', 'fingerprint');
    }

    /** The caller must obtain approval for this exact plan before applying it. */
    public function migrate(array $plan, ?string $ini, string $configRoot): array
    {
        clearstatcache(true);
        if ($this->migration($ini, $configRoot) !== $plan) {
            throw new RuntimeException('Vacation configuration changed after confirmation. Run --check again.');
        }
        $checked = $this->validate($plan['candidate'], $ini, $configRoot);
        if ($checked['warning'] !== null) {
            throw new RuntimeException($checked['warning'].' Migration stopped.');
        }
        $source = $plan['source'];
        $backup = $plan['backup'];
        $target = $plan['target'];
        $switched = false;
        $written = false;
        try {
            if ($backup !== null) {
                if (! is_executable($target) || is_link($source) || ! @link($source, $backup)) {
                    throw new RuntimeException("Check launcher execute permission and backup path $backup. Existing backups are never replaced.");
                }
                $temporary = $source.'.'.bin2hex(random_bytes(8));
                if (! @symlink($target, $temporary)) {
                    @unlink($backup);
                    throw new RuntimeException("Could not stage compatibility link for $source");
                }
                if (! @rename($temporary, $source)) {
                    @unlink($temporary);
                    @unlink($backup);
                    throw new RuntimeException("Could not install compatibility link at $source");
                }
                $switched = true;
                clearstatcache(true);
                if (! is_link($source) || realpath($source) !== realpath($target)) {
                    throw new RuntimeException("Cannot verify link at $source");
                }
            }
            $written = true;
            $this->writeService($plan['candidate']);
        } catch (\Throwable $error) {
            $failures = [];
            if ($switched && ! @rename($backup, $source)) {
                $failures[] = "Restore $source from $backup manually.";
            }
            if ($written) {
                try {
                    $this->writeService($plan['entry']);
                } catch (\Throwable) {
                    $failures[] = 'Check vacation/unix in master.cf immediately.';
                }
            }
            throw new RuntimeException(trim($error->getMessage().' '.implode(' ', $failures)), 0, $error);
        }
        $checked['detail'] = "Migrated vacation/unix to $target. ".($backup ? "Linked $source and preserved $backup. " : "Left $source unchanged. ").'Review and reload Postfix.';

        return $checked;
    }

    private function writeService(string $entry): void
    {
        $this->postconf('-M', 'vacation/unix='.$entry);
        $installed = $this->postconf('-M', 'vacation/unix');
        if (preg_replace('/\s+/', ' ', trim($installed)) !== preg_replace('/\s+/', ' ', trim($entry))) {
            throw new RuntimeException('Could not verify vacation/unix in master.cf.');
        }
    }

    private function validate(string $entry, ?string $ini, string $configRoot): array
    {
        $fields = preg_split('/\s+/', trim($entry), 9);
        if (count($fields) !== 9 || $fields[0] !== 'vacation' || $fields[1] !== 'unix' || $fields[7] !== 'pipe') {
            throw new RuntimeException('Expected vacation/unix to use pipe in master.cf');
        }
        if ($fields[4] === 'y') {
            throw new RuntimeException('The Vacation pipe requires chroot=n for access to the Laravel installation');
        }
        $parts = preg_split('/\s+argv=/', ' '.$fields[8], 2);
        if (count($parts) !== 2 || ! preg_match('/\suser=([^\s:]+)(?::([^\s:]+))?(?=\s|$)/', $parts[0], $user)) {
            throw new RuntimeException('Specify user=account and argv= in the Vacation pipe');
        }
        $args = preg_split('/\s+/', $parts[1]);
        $binary = array_shift($args);
        $direct = str_ends_with($binary, '/vacation.php');
        $script = $direct ? $binary : array_shift($args);
        if (! $script || ! str_starts_with($script, '/') || basename($script) !== 'vacation.php' || ! is_file($script)) {
            throw new RuntimeException('Set argv to an existing absolute path to vacation.php');
        }
        if ($direct) {
            $line = trim((string) file_get_contents($script, false, null, 0, 256));
            $line = trim(explode("\n", $line, 2)[0]);
            if (! preg_match('~^#!\s*(?:/usr/bin/env\s+)?(\S+)$~', $line, $match)) {
                throw new RuntimeException('Expected a PHP shebang in '.$script);
            }
            $binary = $match[1] === 'php' ? '/usr/bin/php' : $match[1];
        }
        if (! preg_match('~^/(?:[^/]+/)*php(?:-?\d+(?:\.\d+)*)?$~D', $binary) || ! is_file($binary)) {
            throw new RuntimeException("Expected an absolute PHP CLI executable, found $binary");
        }
        $this->arguments($args, $ini, $configRoot);
        if (! function_exists('posix_getpwnam') || ! function_exists('posix_geteuid')) {
            throw new RuntimeException('Enable PHP POSIX to verify the Vacation pipe account');
        }
        $account = posix_getpwnam($user[1]);
        if (! $account || ! $account['uid'] || $user[1] === $this->postconf('-xh', 'mail_owner')) {
            throw new RuntimeException('The pipe needs an existing non-root user different from the Postfix mail owner');
        }
        $gid = $account['gid'];
        if (isset($user[2])) {
            $group = posix_getgrnam($user[2]);
            if (! $group) {
                throw new RuntimeException("Unknown pipe group {$user[2]}");
            }
            $gid = $group['gid'];
        }
        $checks = [[$binary, '-x'], [$script, '-r'], [$configRoot.'/config.local.php', '-r']];
        if (basename($configRoot) === 'pfa-config' && $script === dirname($configRoot).'/scripts/vacation.php') {
            $checks[] = [dirname($configRoot).'/ADDITIONS/VIRTUAL_VACATION/vacation.php', '-r'];
        }
        if ($direct) {
            $checks[] = [$script, '-x'];
        }
        if ($ini !== null) {
            $checks[] = [$ini, '-r'];
        }
        $detail = "$user[1] $binary $script";
        foreach ($checks as [$path,$mode]) {
            if (! $this->checkAccess($account['uid'], $gid, $path, $mode)) {
                return ['detail' => $detail, 'warning' => 'Permissions unverified. Run --check as the pipe account or as root with setpriv.'];
            }
        }

        return ['detail' => $detail, 'warning' => null];
    }

    private function arguments(array $args, ?string $ini, string $root): void
    {
        $tail = array_splice($args, -4);
        if (str_replace(['${sender}', '${recipient}'], ['$sender', '$recipient'], $tail) !== ['-f', '$sender', '--', '$recipient']) {
            throw new RuntimeException('End pipe argv with -f ${sender} -- ${recipient}');
        }
        while ($args) {
            [$option,$path] = array_pad(explode('=', array_shift($args), 2), 2, null);
            $path ??= array_shift($args);
            if (! $path || ! str_starts_with($path, '/') || ! in_array($option, ['--config', '--postfixadmin-root'], true)) {
                throw new RuntimeException('Unsupported Vacation pipe arguments. Use absolute --config or --postfixadmin-root paths.');
            }
            $expected = $option === '--config' ? [$ini] : [$root, basename($root) === 'pfa-config' ? dirname($root) : $root];
            if (! realpath($path) || ! in_array(realpath($path), $expected, true)) {
                throw new RuntimeException("Pipe $option differs from the checked configuration. Check using the same options.");
            }
        }
    }

    private function checkAccess(int $uid, int $gid, string $path, string $mode): bool
    {
        if (posix_geteuid() === $uid && posix_getegid() === $gid) {
            $allowed = $mode === '-x' ? is_executable($path) : is_readable($path);
        } elseif (posix_geteuid() === 0 && is_executable('/usr/bin/setpriv') && is_executable('/usr/bin/test') && function_exists('proc_open')) {
            $proc = proc_open(['/usr/bin/setpriv', "--reuid=$uid", "--regid=$gid", '--clear-groups', '--', '/usr/bin/test', $mode, $path], [], $pipes);
            if (! is_resource($proc)) {
                return false;
            }
            $allowed = proc_close($proc) === 0;
        } else {
            return false;
        }
        if (! $allowed) {
            throw new RuntimeException("Pipe account failed permission check ($mode) for $path");
        }

        return true;
    }
}
