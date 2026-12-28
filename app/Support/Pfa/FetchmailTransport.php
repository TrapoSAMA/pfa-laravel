<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use RuntimeException;

final class FetchmailTransport
{
    public static function quoteValue(#[\SensitiveParameter] string $value): string
    {
        if (strpbrk($value, "\r\n\0") !== false) {
            throw new RuntimeException('A rule contains an invalid control character');
        }

        // Numeric escapes keep quotes out of the Fetchmail lexer delimiters.
        return '"' . strtr($value, ['\\' => '\x5c', '"' => '\x22']) . '"';
    }

    public static function enabled(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    public static function destinationAllowed(#[\SensitiveParameter] array $rule, string $allowedEndpoints): bool
    {
        $server = strtolower((string) ($rule['src_server'] ?? ''));
        $port = (string) ($rule['src_port'] ?? '');
        if (!preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/', $server) || !FetchmailRunner::validPort($port)) {
            return false;
        }

        return in_array($server . ':' . (int) $port, array_map('trim', explode(',', strtolower($allowedEndpoints))), true);
    }

    public static function fetchmailConfig(#[\SensitiveParameter] array $rule, #[\SensitiveParameter] array $settings, #[\SensitiveParameter] string $password): string
    {
        $protocol = strtoupper((string) $rule['protocol']);
        if (!preg_match('/^[A-Z0-9-]+$/D', $protocol)) {
            throw new RuntimeException('Invalid protocol');
        }
        $port = (string) $rule['src_port'];
        $poll = 'poll ' . self::quoteValue((string) $rule['src_server']) . " with proto $protocol";
        if ($port !== '' && $port !== '0') {
            if (!FetchmailRunner::validPort($port)) {
                throw new RuntimeException('Invalid source port');
            }
            $poll .= " service $port";
        }
        $user = 'user ' . self::quoteValue((string) $rule['src_user']) . ' there with password ' . self::quoteValue($password);
        if ($rule['src_folder'] !== null && $rule['src_folder'] !== '') {
            $user .= ' folder ' . self::quoteValue((string) $rule['src_folder']);
        }
        $mailbox = (string) $rule['mailbox'];
        if ($rule['mda'] === 'dovecot') {
            $binary = $settings['dovecot_deliver'];
            if (!str_starts_with($binary, '/') || !is_file($binary) || !is_executable($binary)
                || str_contains($binary . $mailbox, '%')) {
                throw new RuntimeException('Dovecot delivery requires an executable absolute dovecot_deliver');
            }
            // Reject percent directives before Fetchmail hands the MDA command to a shell.
            $command = escapeshellarg($binary) . ' -d ' . escapeshellarg($mailbox);
            $user .= ' mda ' . self::quoteValue($command);
        } elseif (!empty($rule['mda'])) {
            $user .= ' mda ' . $rule['mda'];
        }
        $user .= ' is ' . self::quoteValue($mailbox) . ' here';
        foreach (['keep' => 'keep', 'fetchall' => 'fetchall', 'usessl' => 'ssl', 'sslcertck' => 'sslcertck'] as $column => $flag) {
            if (self::enabled($rule[$column])) {
                $user .= " $flag";
            }
        }
        if (self::enabled($rule['sslcertck']) && !empty($rule['sslcertpath'])) {
            $user .= ' sslcertpath ' . self::quoteValue((string) $rule['sslcertpath']);
        }
        if (!empty($rule['sslfingerprint'])) {
            $user .= ' sslfingerprint ' . self::quoteValue((string) $rule['sslfingerprint']);
        }
        if (!empty($rule['extra_options'])) {
            $user .= ' ' . $rule['extra_options'];
        }

        return "set postmaster \"postmaster\"\nset nobouncemail\nset no spambounce\nset properties \"\"\nset syslog\n\n"
            . "$poll\n\t$user\n";
    }

    public static function runFetchmail(#[\SensitiveParameter] array $settings, #[\SensitiveParameter] string $configuration): array
    {
        $path = tempnam($settings['run_dir'], 'fetchmail-');
        if ($path === false) {
            throw new RuntimeException('Cannot create temporary Fetchmail configuration');
        }
        try {
            if (dirname($path) !== realpath($settings['run_dir']) || !chmod($path, 0600)
                || file_put_contents($path, $configuration) !== strlen($configuration)) {
                throw new RuntimeException('Cannot write private temporary Fetchmail configuration');
            }
            $process = proc_open(
                [$settings['fetchmail_binary'], '-f', $path, '--pidfile', $settings['run_dir'] . '/fetchmail.pid'],
                [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start Fetchmail');
            }
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($process);

            return [$output === false ? '' : $output, $status];
        } finally {
            unlink($path);
        }
    }

    public static function hasGetmail6(string $path): bool
    {
        if (!FetchmailRunner::hasFetchmailBinary($path) || !function_exists('proc_open')) {
            return false;
        }
        $process = @proc_open([$path, '--version'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            return false;
        }
        $deadline = microtime(true) + 4;
        stream_set_blocking($pipes[1], false);
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        $line = fgets($pipes[1], 128);
        fclose($pipes[1]);
        proc_close($process);

        return $status['exitcode'] === 0 && preg_match('/^getmail\s+6\.\d+/i', (string) $line) === 1;
    }

    public static function getmailConfig(#[\SensitiveParameter] array $rule, #[\SensitiveParameter] array $settings, string $tokenPath): string
    {
        $folder = ($rule['src_folder'] ?? '') ?: 'INBOX';
        $address = '/^[a-z0-9_.+][a-z0-9_.+-]*@[a-z0-9.-]+$/iD';
        $dovecot = ($rule['mda'] ?? '') === 'dovecot';
        $delivery = $dovecot ? $settings['dovecot_deliver'] : '/usr/sbin/sendmail';
        if (!FetchmailOAuth::oauthProvider($rule) || !preg_match($address, $rule['src_user']) || !preg_match($address, $rule['mailbox'])
            || !preg_match('~^[a-zA-Z0-9_./ -]+$~D', $folder) || !preg_match('~^/[a-zA-Z0-9_./-]+$~D', $tokenPath)
            || !preg_match('~^/[a-zA-Z0-9_./-]+$~D', $delivery) || !empty($rule['extra_options'])
            || !in_array($rule['mda'] ?? '', ['', 'dovecot'], true) || !empty($rule['sslfingerprint']) || !empty($rule['sslcertpath'])) {
            throw new RuntimeException('Unsupported OAuth rule settings');
        }
        $arg = $dovecot ? '-d' : '--';
        $delete = self::enabled($rule['keep']) ? 'false' : 'true';
        $search = self::enabled($rule['fetchall']) ? '' : "imap_search = UNSEEN\n";
        $all = self::enabled($rule['fetchall']) ? 'true' : 'false';

        return "[retriever]\ntype = SimpleIMAPSSLRetriever\nserver = {$rule['src_server']}\nport = 993\n"
            . "username = {$rule['src_user']}\nuse_xoauth2 = true\npassword_command = ('/bin/cat', '$tokenPath')\n"
            . "ca_certs = /etc/ssl/certs/ca-certificates.crt\nmailboxes = ('$folder',)\n"
            . $search . "[destination]\ntype = MDA_external\npath = $delivery\narguments = ('$arg', '{$rule['mailbox']}')\n"
            . "[options]\nread_all = $all\ndelete = $delete\n";
    }

    public static function pollOAuth(#[\SensitiveParameter] array $settings, #[\SensitiveParameter] array $rule): array
    {
        if (!self::hasGetmail6($settings['getmail_binary'])) {
            return ['getmail6 missing or not executable', 2];
        }
        $provider = FetchmailOAuth::oauthProvider($rule);
        if (!$provider || !str_starts_with($rule['validation_state'] ?? '', 'ok:') || !$settings['oauth_file']
            || !function_exists('curl_init')) {
            return ['Check OAuth configuration and validation', 2];
        }
        $dir = $settings['run_dir'] . '/getmail-' . (int) $rule['id'] . '-' . substr(hash('sha256', $rule['src_server'] . ':' . $rule['src_user']), 0, 16);
        if (!is_dir($dir) && !@mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot create getmail state directory');
        }
        if (is_link($dir) || (fileperms($dir) & 0077) !== 0) {
            throw new RuntimeException('getmail state directory must be private');
        }
        $token = $dir . '/' . bin2hex(random_bytes(16));
        $configuration = self::getmailConfig($rule, $settings, $token);
        [$access, $status] = FetchmailOAuth::renew($settings, $rule, $provider, true);
        if ($status !== 0) {
            return [$access, $status];
        }

        return self::deliverOAuth($settings['getmail_binary'], $dir, $token, $configuration, $access);
    }

    public static function deliverOAuth(string $binary, string $dir, string $token, #[\SensitiveParameter] string $configuration, #[\SensitiveParameter] string $access): array
    {
        $rc = $token . '.rc';
        $mask = umask(0077);
        try {
            if (file_put_contents($token, $access) !== strlen($access) || file_put_contents($rc, $configuration) !== strlen($configuration)) {
                throw new RuntimeException('Cannot prepare getmail credentials');
            }
            $process = proc_open([$binary, '--getmaildir', $dir, '--rcfile', $rc],
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
            return is_resource($process) && proc_close($process) === 0 ? ['getmail6 OK', 0] : ['getmail6 polling failed', 2];
        } finally {
            umask($mask);
            @unlink($token);
            @unlink($rc);
        }
    }

    public const CONNECTION_FIELDS = [
        'mailbox', 'src_server', 'src_port', 'src_auth', 'src_user', 'src_password', 'src_folder',
        'protocol', 'usessl', 'sslcertck', 'sslcertpath', 'sslfingerprint', 'extra_options',
    ];

    public static function connectionChanged(#[\SensitiveParameter] array $current, #[\SensitiveParameter] array $input): bool
    {
        foreach (self::CONNECTION_FIELDS as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            $previous = $current[$key] ?? null;
            $same = match ($key) {
                'usessl', 'sslcertck' => self::enabled($value) === self::enabled($previous),
                'src_port' => (int) $value === (int) $previous,
                default => (string) $value === (string) $previous,
            };
            if (!$same) {
                return true;
            }
        }

        return false;
    }

    public static function pendingValidation(): string
    {
        return 'pending:' . bin2hex(random_bytes(16));
    }

    public const VALIDATION_OUTCOMES = ['ok', 'getmail_missing', 'oauth_config', 'oauth_retry', 'auth', 'app_password', 'web_login', 'tls', 'network', 'dns', 'refused', 'unreachable', 'protocol', 'server', 'unsupported', 'timeout', 'error'];

    public static function validationLabel(string $state): string
    {
        $status = explode(':', $state, 2)[0];

        return 'pFetchmail_validation_' . (in_array($status, self::VALIDATION_OUTCOMES, true) ? $status : 'pending');
    }

    public static function validationExitCode(string $state): ?string
    {
        $pieces = explode(':', $state, 3);

        return count($pieces) === 3 && ctype_digit($pieces[1]) ? $pieces[1] : null;
    }

    public static function classifyValidationFailure(int $code, #[\SensitiveParameter] string $diagnostic): string
    {
        $cause = match (true) {
            $code === 3 && (bool) preg_match('/application[- ]specific password required|application password required/i', $diagnostic) => 'app_password',
            $code === 3 && (bool) preg_match('/web login required|log in via your web browser|sign in via your web browser/i', $diagnostic) => 'web_login',
            $code === 3 => 'auth',
            (bool) preg_match('/certificate|handshake|SSL connection|TLS connection/i', $diagnostic) => 'tls',
            $code === 11 || (bool) preg_match('/getaddrinfo|name or service not known|host not found|could not resolve|temporary failure in name resolution/i', $diagnostic) => 'dns',
            (bool) preg_match('/connection refused/i', $diagnostic) => 'refused',
            (bool) preg_match('/network is unreachable|no route to host|host is unreachable/i', $diagnostic) => 'unreachable',
            (bool) preg_match('/timed out|timeout/i', $diagnostic) => 'timeout',
            $code === 4 => 'protocol',
            $code === 7 => 'server',
            $code === 2 => 'network',
            default => 'error',
        };

        return $code >= 0 && $code <= 255 ? $cause . ':' . $code : $cause;
    }

    public static function checkConnection(#[\SensitiveParameter] array $rule, string $binary, string $allowedEndpoints, string $keyFile): string
    {
        if (!self::destinationAllowed($rule, $allowedEndpoints)
            || !in_array(strtoupper((string) $rule['protocol']), ['IMAP', 'POP3'], true)
            || !in_array(strtolower((string) ($rule['src_auth'] ?? '')), ['', 'password', 'any'], true)
            || !empty($rule['extra_options'])
            || !in_array($rule['mda'] ?? null, [null, '', 'dovecot'], true)
            || (strtoupper((string) $rule['protocol']) === 'POP3' && !empty($rule['src_folder']))) {
            return 'unsupported';
        }
        if (!FetchmailRunner::hasFetchmailBinary($binary) || !function_exists('proc_open')) {
            return 'error';
        }
        try {
            $password = FetchmailOAuth::decodePassword((string) $rule['src_password'], $keyFile);
        } catch (RuntimeException) {
            return 'error';
        }
        if ($password === '') {
            return 'auth';
        }
        $directory = sys_get_temp_dir() . '/pfa-fetch-check-' . bin2hex(random_bytes(16));
        if (!mkdir($directory, 0700)) {
            return 'error';
        }
        $path = tempnam($directory, 'rc-');
        if ($path === false || dirname($path) !== $directory) {
            if ($path !== false) {
                unlink($path);
            }
            rmdir($directory);

            return 'error';
        }
        try {
            $rule['mda'] = '';
            $rule['fetchall'] = false;
            $rule['keep'] = true;
            $rule['sslcertck'] = true;
            $configuration = self::fetchmailConfig($rule, FetchmailRunner::DEFAULTS, $password);
            $configuration = str_replace("set syslog\n", '', $configuration);
            if (!chmod($path, 0600) || file_put_contents($path, $configuration) !== strlen($configuration)) {
                return 'error';
            }
            $environment = ['LC_ALL' => 'C'] + getenv();
            $command = [$binary, '--check', '--nodetach', '--timeout', '8', '-f', $path, '--pidfile', $path . '.pid', '--idfile', $path . '.ids'];
            if (in_array(strtolower((string) $rule['src_server']), ['imap.gmail.com', 'pop.gmail.com'], true)) {
                // Gmail sends its reason on the protocol channel. Retain only the classified result.
                $command[] = '--verbose';
            }
            $process = proc_open(
                $command,
                [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
                $pipes,
                env_vars: $environment
            );
            if (!is_resource($process)) {
                return 'error';
            }
            stream_set_blocking($pipes[1], false);
            $deadline = hrtime(true) + 12_000_000_000;
            $diagnostic = '';
            try {
                do {
                    $chunk = fread($pipes[1], 8192);
                    if (is_string($chunk)) {
                        $diagnostic = substr($diagnostic . $chunk, -8192);
                    }
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        $diagnostic .= stream_get_contents($pipes[1]) ?: '';
                        break;
                    }
                    usleep(50_000);
                } while (hrtime(true) < $deadline);
                if ($status['running']) {
                    proc_terminate($process, 9);

                    return 'timeout';
                }
                $code = $status['exitcode'];
            } finally {
                fclose($pipes[1]);
                proc_close($process);
            }
            if (in_array($code, [0, 1], true)) {
                return 'ok';
            }
            return self::classifyValidationFailure($code, $diagnostic);
        } catch (RuntimeException) {
            return 'error';
        } finally {
            foreach (glob($directory . '/*') ?: [] as $temporary) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
            rmdir($directory);
        }
    }
}
