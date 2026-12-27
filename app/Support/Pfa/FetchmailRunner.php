<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Foundation\Bootstrap;
use PDO;
use RuntimeException;
use Throwable;

final class FetchmailRunner
{
    public const DEFAULT_CONFIG = '/etc/postfixadmin/fetchmail.ini';
    public const LEGACY_CONFIG = '/etc/mail/postfixadmin/fetchmail.conf';
    public const LEGACY_OVERRIDE = '/etc/fetchmail-all/config';

    public const DEFAULTS = [
        'bootstrap' => 'light',
        'db_type' => 'Pg',
        'db_host' => '127.0.0.1',
        'db_name' => 'postfix',
        'db_username' => 'mail',
        'db_password' => '',
        'db_port' => '',
        'db_socket' => '',
        'db_use_ssl' => '0',
        'db_ssl_key' => '',
        'db_ssl_cert' => '',
        'db_ssl_ca' => '',
        'db_ssl_ca_path' => '',
        'db_ssl_cipher' => '',
        'db_ssl_verify_server_cert' => '1',
        'db_table' => 'fetchmail',
        'require_validation' => 'NO',
        'run_dir' => '/var/lib/postfixadmin/fetchmail',
        'dovecot_deliver' => '/usr/lib/dovecot/deliver',
        'fetchmail_binary' => '/usr/bin/fetchmail',
        'oauth_file' => '',
        'getmail_binary' => '/usr/bin/getmail',
        'postfixadmin_root' => '',
        'allowed_endpoints' => '',
        'password_key_file' => '',
    ];

    public static function arguments(array $argv): array
    {
        $options = ['config' => self::DEFAULT_CONFIG, 'run-dir' => null, 'legacy-config' => null, 'postfixadmin-root' => null, 'no-import' => false, 'mode' => 'run'];
        for ($index = 1; $index < count($argv); ++$index) {
            $option = $argv[$index];
            if ($option === '--test' && $options['mode'] === 'run') {
                $id = filter_var($argv[++$index] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    throw new RuntimeException('--test requires a positive numeric rule ID');
                }
                $options['mode'] = 'test';
                $options['id'] = $id;
            } elseif (in_array($option, ['--config', '--run-dir', '--legacy-config', '--postfixadmin-root'], true)) {
                $path = $argv[++$index] ?? '';
                if ($path === '' || str_starts_with($path, '--')) {
                    throw new RuntimeException("Missing path for $option");
                }
                $options[substr($option, 2)] = $path;
            } elseif ($option === '--no-import') {
                $options['no-import'] = true;
            } elseif (in_array($option, ['--check', '--fix', '--init-config', '--check-config', '--check-dependencies', '--help'], true) && $options['mode'] === 'run') {
                $options['mode'] = substr($option, 2);
            } else {
                throw new RuntimeException('Invalid arguments. See --help.');
            }
        }
        if (($options['run-dir'] !== null || $options['legacy-config'] !== null || $options['postfixadmin-root'] !== null || $options['no-import']) && $options['mode'] !== 'init-config') {
            throw new RuntimeException('Setup options require --init-config');
        }
        if ($options['legacy-config'] !== null && $options['no-import']) {
            throw new RuntimeException('Choose either --legacy-config or --no-import');
        }

        return $options;
    }

    public static function importLegacy(string $path): array
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException("Cannot read legacy configuration: $path");
        }
        $values = [];
        $unresolved = [];
        foreach ($lines as $index => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || preg_match('/^1\s*;\s*(?:#.*)?$/D', $line)) {
                continue;
            }
            // Accept literal assignments. Perl expressions and executable statements require manual review.
            if (preg_match(<<<'REGEX'
    ~^\$([a-z_]+)\s*=\s*(?:'((?:\\['\\]|[^'\\])*)'|"((?:\\["\\$@]|[^"\\$@])*)")\s*;\s*(?:#.*)?$~D
    REGEX, $line, $matches, PREG_UNMATCHED_AS_NULL) && array_key_exists($matches[1], self::DEFAULTS)) {
                $values[$matches[1]] = preg_replace('~\\\\(.)~s', '$1', $matches[2] ?? $matches[3]);
                continue;
            }
            $unresolved[] = $index + 1;
        }
        if ($unresolved !== []) {
            throw new RuntimeException("Review unsupported Perl configuration in $path at lines " . implode(', ', $unresolved));
        }

        return $values;
    }

    public static function postfixAdminConfigDirectory(?string $explicit): ?string
    {
        $environment = getenv('POSTFIXADMIN_ROOT');
        if ($explicit === null && is_string($environment) && $environment !== '') {
            $explicit = $environment;
        }
        $candidates = $explicit === null
            ? [dirname(__DIR__), dirname(__DIR__, 3), '/var/www/html/postfixadmin', '/var/www/postfixadmin', '/usr/share/postfixadmin', '/opt/postfixadmin']
            : [$explicit];
        foreach ($candidates as $candidate) {
            foreach ([$candidate . '/pfa-config', $candidate] as $directory) {
                $resolved = realpath($directory);
                if ($resolved !== false && is_file($resolved . '/config.inc.php') && is_file($resolved . '/config.local.php')) {
                    return $resolved;
                }
            }
        }
        if ($explicit !== null) {
            throw new RuntimeException('PostfixAdmin configuration was not found at ' . $explicit);
        }

        return null;
    }

    public static function postfixAdminDatabase(string $root, string $bootstrap = 'light'): array
    {
        $directory = self::postfixAdminConfigDirectory($root);
        $file = $directory . '/config.inc.php';
        if (!is_readable($file) || !is_readable($directory . '/config.local.php')) {
            throw new RuntimeException('The service user cannot read the PostfixAdmin configuration at ' . $directory);
        }
        $previous = $GLOBALS['CONF'] ?? null;
        $hadPrevious = array_key_exists('CONF', $GLOBALS);
        ob_start();
        try {
            $configuration = (static function (string $file) use ($bootstrap): mixed {
                global $CONF;
                $CONF = [];
                $directory = dirname($file);
                $root = dirname($directory);
                if (basename($directory) === 'pfa-config' && is_file($root . '/bootstrap/app.php')) {
                    require_once $root . '/vendor/autoload.php';
                    $application = require $root . '/bootstrap/app.php';
                    if ($bootstrap === 'light') {
                        $application->bootstrapWith([
                            Bootstrap\LoadEnvironmentVariables::class,
                            Bootstrap\LoadConfiguration::class,
                            Bootstrap\HandleExceptions::class,
                            Bootstrap\RegisterFacades::class,
                            Bootstrap\SetRequestForConsole::class,
                        ]);
                    } else {
                        $application->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    }
                    $application->make(\App\Support\PostfixAdmin::class)->boot();
                } else {
                    require $file;
                }

                return $CONF;
            })($file);
        } catch (Throwable) {
            throw new RuntimeException('Cannot load the PostfixAdmin configuration at ' . $directory);
        } finally {
            ob_end_clean();
            if ($hadPrevious) {
                $GLOBALS['CONF'] = $previous;
            } else {
                unset($GLOBALS['CONF']);
            }
        }
        if (!is_array($configuration)) {
            throw new RuntimeException('PostfixAdmin configuration did not produce database settings');
        }
        $type = match (strtolower((string) ($configuration['database_type'] ?? ''))) {
            'mysql', 'mysqli', 'mariadb' => 'mysql',
            'pgsql', 'postgresql', 'postgres', 'pg' => 'Pg',
            'sqlite', 'sqlite3' => 'SQLite',
            default => throw new RuntimeException('Unsupported PostfixAdmin database type'),
        };
        $mapping = $configuration['database_tables'] ?? [];
        $settings = [
            'db_type' => $type,
            'fetchmail_binary' => (string) ($configuration['fetchmail_binary'] ?? self::DEFAULTS['fetchmail_binary']),
            'oauth_file' => (string) ($configuration['fetchmail_oauth_file'] ?? ''),
            'getmail_binary' => (string) ($configuration['getmail_binary'] ?? self::DEFAULTS['getmail_binary']),
            'allowed_endpoints' => (string) ($configuration['fetchmail_allowed_endpoints'] ?? ''),
            'password_key_file' => (string) ($configuration['fetchmail_password_key_file'] ?? ''),
            'require_validation' => self::validationRequired($configuration['fetchmail_validation_enabled'] ?? false) ? 'YES' : 'NO',
            'db_table' => (string) ($configuration['database_prefix'] ?? '') . (string) ($mapping['fetchmail'] ?? 'fetchmail'),
        ];
        foreach ([
            'host' => 'host', 'port' => 'port', 'name' => 'name', 'username' => 'user',
            'password' => 'password', 'socket' => 'socket', 'ssl_key' => 'ssl_key',
            'ssl_cert' => 'ssl_cert', 'ssl_ca' => 'ssl_ca', 'ssl_ca_path' => 'ssl_ca_path',
            'ssl_cipher' => 'ssl_cipher',
        ] as $setting => $source) {
            $settings['db_' . $setting] = (string) ($configuration['database_' . $source] ?? '');
        }
        $settings['db_use_ssl'] = filter_var($configuration['database_use_ssl'] ?? false, FILTER_VALIDATE_BOOL) ? '1' : '0';
        $settings['db_ssl_verify_server_cert'] = filter_var($configuration['database_ssl_verify_server_cert'] ?? true, FILTER_VALIDATE_BOOL) ? '1' : '0';

        return $settings;
    }

    public static function ensureRunDirectory(string $path): void
    {
        if (!str_starts_with($path, '/') || trim($path, '/') === '') {
            throw new RuntimeException('run_dir must be an absolute directory path other than /');
        }
        if (!is_dir($path)) {
            $parent = dirname($path);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new RuntimeException("Cannot create parent of run_dir: $parent. Provision it for the cron account.");
            }
            if (!@mkdir($path, 0700) && !is_dir($path)) {
                throw new RuntimeException("Cannot create run_dir: $path. Provision it for the cron account.");
            }
        }
        if (!is_writable($path) || !is_executable($path)) {
            throw new RuntimeException("run_dir is not writable or accessible: $path. Check permissions for the cron account.");
        }
    }

    public static function initialize(string $destination, ?string $legacyOverride, bool $skipImport, ?string $root, ?string $runDir = null): void
    {
        $directory = self::postfixAdminConfigDirectory($root);
        $settings = self::DEFAULTS;
        if ($directory !== null) {
            $database = self::postfixAdminDatabase($directory);
            $settings = array_diff_key($settings, $database);
            $settings['postfixadmin_root'] = $directory;
        }
        $sources = $skipImport ? [] : [self::LEGACY_CONFIG, $legacyOverride ?? self::LEGACY_OVERRIDE];
        foreach ($sources as $source) {
            if (file_exists($source) || is_link($source) || $source === $legacyOverride) {
                $settings = array_replace($settings, self::importLegacy($source));
            }
        }
        if ($runDir !== null) {
            $settings['run_dir'] = $runDir;
        }
        $contents = "; Review these settings, then run --check-config.\n";
        foreach ($settings as $key => $value) {
            if (str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new RuntimeException("Cannot write a multiline INI setting: $key");
            }
            $contents .= "$key = \"$value\"\n";
        }
        if (@parse_ini_string($contents, false, INI_SCANNER_RAW) !== $settings) {
            throw new RuntimeException('An imported value cannot be represented in the generated INI.');
        }
        if (file_exists($destination) || is_link($destination)) {
            throw new RuntimeException("Configuration already exists: $destination. Use --check-config to verify it.");
        }
        self::ensureRunDirectory($settings['run_dir']);
        $parent = dirname($destination);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException("Cannot create configuration directory: $parent");
        }
        $previousMask = umask(0077);
        try {
            $handle = @fopen($destination, 'xb');
        } finally {
            umask($previousMask);
        }
        if ($handle === false) {
            throw new RuntimeException("Cannot create $destination. Check the parent directory and whether the file already exists.");
        }
        $written = fwrite($handle, $contents);
        $closed = fclose($handle);
        if ($written !== strlen($contents) || !$closed) {
            unlink($destination);
            throw new RuntimeException("Could not write $destination");
        }
        fwrite(STDOUT, "Run directory: " . $settings['run_dir'] . ". The cron account needs write access here and read access to the INI.\n");
        fwrite(STDOUT, "Created $destination. Review its settings and run --check-config.\n");
    }

    public static function readConfig(string $path): array
    {
        $values = @parse_ini_file($path, false, INI_SCANNER_RAW);
        if ($values === false) {
            throw new RuntimeException("Cannot read or parse $path. Use --init-config to create it.");
        }
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, self::DEFAULTS) || !is_string($value) || strpbrk($value, "\r\n\0") !== false) {
                throw new RuntimeException('Unknown or invalid INI setting: ' . $key);
            }
        }
        $root = $values['postfixadmin_root'] ?? '';
        $bootstrap = $values['bootstrap'] ?? 'light';
        if (!in_array($bootstrap, ['light', 'full'], true)) {
            throw new RuntimeException('bootstrap must be light or full');
        }
        $database = $root === '' ? [] : self::postfixAdminDatabase($root, $bootstrap);

        return array_replace(self::DEFAULTS, $database, $values);
    }

    public static function loadConfig(string $path): array
    {
        $settings = self::readConfig($path);
        self::validateConfig($settings);

        return $settings;
    }

    public static function validationRequired(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (is_string($value) ? strtoupper(trim($value)) : null) {
            'YES' => true,
            'NO' => false,
            default => throw new RuntimeException('require_validation must be YES or NO'),
        };
    }

    public static function validateConfig(array $settings): void
    {
        self::validationRequired($settings['require_validation']);
        if ($settings['password_key_file'] !== '') {
            FetchmailOAuth::passwordKey($settings['password_key_file']);
        }
        if (!in_array($settings['db_type'], ['Pg', 'mysql', 'SQLite'], true)) {
            throw new RuntimeException('db_type must be Pg, mysql or SQLite');
        }
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $settings['db_table'])) {
            throw new RuntimeException('db_table must be a simple SQL identifier');
        }
        if ($settings['db_type'] === 'SQLite') {
            if (!str_starts_with($settings['db_name'], '/') || !is_file($settings['db_name'])) {
                throw new RuntimeException('db_name must be the absolute path to an existing SQLite database');
            }
        } elseif ($settings['db_name'] === ''
            || strpbrk($settings['db_name'] . $settings['db_host'] . $settings['db_socket'], ";\r\n\0") !== false
            || ($settings['db_port'] !== '' && !self::validPort($settings['db_port']))) {
            throw new RuntimeException('Invalid database host, name or port');
        }
        self::ensureRunDirectory($settings['run_dir']);
        if (!self::hasFetchmailBinary($settings['fetchmail_binary'])) {
            throw new RuntimeException('Fetchmail executable missing or not executable: ' . $settings['fetchmail_binary']);
        }
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is required to run Fetchmail');
        }

    }

    public static function hasFetchmailBinary(string $path): bool
    {
        return str_starts_with($path, '/') && is_file($path) && is_executable($path);
    }

    public static function checkDependencies(string $path): int
    {
        $settings = self::DEFAULTS;
        $configReady = false;
        if (file_exists($path) || is_link($path)) {
            try {
                $settings = self::readConfig($path);
                $configReady = true;
                fwrite(STDOUT, "OK INI configuration: $path\n");
            } catch (RuntimeException $exception) {
                fwrite(STDOUT, 'FAILED Configuration: ' . $exception->getMessage() . "\n");
            }
        } else {
            fwrite(STDOUT, "MISSING INI configuration: $path (use --init-config)\n");
        }

        $binary = $settings['fetchmail_binary'];
        $drivers = class_exists(PDO::class) ? PDO::getAvailableDrivers() : [];
        $driver = match ($settings['db_type']) {
            'Pg' => 'pgsql',
            'mysql' => 'mysql',
            'SQLite' => 'sqlite',
            default => null,
        };
        $checks = [
            'PHP CLI ' . PHP_VERSION . ' (requires PHP 8.2+)' => PHP_VERSION_ID >= 80200,
            'Fetchmail executable: ' . $binary => self::hasFetchmailBinary($binary),
            'Process execution (proc_open)' => function_exists('proc_open'),
            'System logging (syslog)' => function_exists('openlog') && function_exists('syslog') && function_exists('closelog'),
            $configReady ? 'PDO driver: ' . ($driver ?? 'unsupported database type')
                : 'PDO driver (MySQL, PostgreSQL or SQLite)' => $configReady
                    ? in_array($driver, $drivers, true)
                    : array_intersect(['mysql', 'pgsql', 'sqlite'], $drivers) !== [],
        ];
        if ($settings['oauth_file'] !== '') {
            $checks['getmail6: ' . $settings['getmail_binary']] = FetchmailTransport::hasGetmail6($settings['getmail_binary']);
        }
        if ($settings['oauth_file'] === '') {
            $optional = FetchmailTransport::hasGetmail6($settings['getmail_binary']) ? 'OK' : 'MISSING';
            fwrite(STDOUT, "$optional getmail6 (optional, OAuth disabled): " . $settings['getmail_binary'] . "\n");
        }
        $ready = $configReady;
        foreach ($checks as $label => $passed) {
            fwrite(STDOUT, ($passed ? 'OK ' : 'FAILED ') . $label . "\n");
            $ready = $ready && $passed;
        }
        if (!$ready) {
            fwrite(STDOUT, "NOT TESTED Runtime directory and database query\n");

            return 1;
        }
        try {
            self::validateConfig($settings);
            (new FetchmailRepository($settings))->due(checkOnly: true);
        } catch (\PDOException) {
            fwrite(STDOUT, "FAILED Database query: cannot query the Fetchmail table\n");

            return 1;
        } catch (RuntimeException $exception) {
            fwrite(STDOUT, 'FAILED Configuration: ' . $exception->getMessage() . "\n");

            return 1;
        }
        fwrite(STDOUT, "OK Runtime directory and database query\n");

        return 0;
    }

    public static function validPort(string $port): bool
    {
        return ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535;
    }

    public static function run(array $settings): int
    {
        $lock = @fopen($settings['run_dir'] . '/fetchmail-php.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the Fetchmail lock');
        }
        openlog('fetchmail-all', LOG_PID, LOG_MAIL);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    syslog(LOG_INFO, 'A Fetchmail PHP run already holds the lock');

                    return 0;
                }
                throw new RuntimeException('Cannot acquire the Fetchmail lock');
            }
            $rules = new FetchmailRepository($settings);
            $result = 0;
            foreach ($rules->due() as $rule) {
                $id = (int) $rule['id'];
                try {
                    if (isset($rule['validation_state'])) {
                        $current = $rules->due(id: $id)[0] ?? null;
                        if ($current === null) {
                            continue;
                        }
                        $rule = $current;
                    }
                    if (!FetchmailTransport::destinationAllowed($rule, $settings['allowed_endpoints']) || !empty($rule['extra_options'])
                        || !in_array($rule['mda'], [null, '', 'dovecot'], true)) {
                        throw new RuntimeException('Fetchmail destination or execution options are not authorized');
                    }
                    if (str_starts_with((string) $rule['src_password'], 'oauth:')) {
                        [$output, $status] = FetchmailTransport::pollOAuth($settings, $rule);
                        $rules->recordAttempt($id, $output, $status, $rule['validation_state'] ?? null);
                        if ($status !== 0) {
                            $result = 1;
                            syslog(LOG_ERR, "Rule $id: $output");
                            fwrite(STDERR, "Rule $id: $output\n");
                        }
                        continue;
                    }
                    $password = FetchmailOAuth::decodePassword((string) $rule['src_password'], $settings['password_key_file']);
                    [$output, $status] = FetchmailTransport::runFetchmail($settings, FetchmailTransport::fetchmailConfig($rule, $settings, $password));
                    if (!in_array($status, [0, 1], true)) {
                        $output .= ($output === '' ? '' : "\n") . "Fetchmail exit status $status";
                    }
                    $rules->recordAttempt(
                        $id,
                        $password === '' ? $output : str_replace($password, '[redacted]', $output),
                        $status,
                        $rule['validation_state'] ?? null
                    );
                    syslog(LOG_INFO, "Rule $id: Fetchmail exit status $status");
                } catch (\PDOException) {
                    throw new RuntimeException("Cannot record Fetchmail attempt for rule $id");
                } catch (RuntimeException $exception) {
                    $result = 1;
                    syslog(LOG_ERR, "Rule $id: " . $exception->getMessage());
                    fwrite(STDERR, "Rule $id: " . $exception->getMessage() . "\n");
                }
            }

            return $result;
        } finally {
            fclose($lock);
            closelog();
        }
    }

    private static function repairDirectory(string $path): void
    {
        if (is_dir($path)) {
            $path = rtrim($path, '/');
            if (!str_starts_with($path, '/') || realpath($path) !== $path || !function_exists('posix_geteuid')
                || fileowner($path) !== posix_geteuid() || !in_array(basename($path), ['fetchmail', 'fetchmail-php'], true)) {
                throw new RuntimeException('Check ownership and permissions manually for this run_dir');
            }
            if (!chmod($path, 0700)) {
                throw new RuntimeException("Cannot repair permissions on $path");
            }
        }
        self::ensureRunDirectory($path);
        fwrite(STDOUT, "OK Private runtime directory: $path\n");
    }

    private static function testRule(array $settings, int $id): int
    {
        $rule = (new FetchmailRepository($settings))->forConnectionTest($id);
        $allowed = $settings['allowed_endpoints'];
        $key = $settings['password_key_file'];
        if (!str_starts_with($rule['src_password'], 'oauth:')) {
            $status = FetchmailTransport::checkConnection($rule, $settings['fetchmail_binary'], $allowed, $key);
        } else {
            $provider = FetchmailOAuth::oauthProvider($rule);
            if (!$provider || !FetchmailTransport::destinationAllowed($rule, $allowed)) {
                throw new RuntimeException('Unsupported OAuth destination');
            }
            if (!FetchmailTransport::hasGetmail6($settings['getmail_binary'])) {
                throw new RuntimeException('getmail6 missing or not executable');
            }
            FetchmailTransport::getmailConfig($rule, $settings, '/tmp/check');
            $lock = fopen($settings['run_dir'].'/fetchmail-php.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Fetchmail is busy');
            }
            try {
                [$access, $code] = FetchmailOAuth::renew($settings, $rule, $provider, false);
                if ($code !== 0) {
                    throw new RuntimeException($access);
                }
                $status = FetchmailOAuth::checkMailbox($rule, $access) ? 'ok' : 'auth';
            } finally {
                fclose($lock);
            }
        }
        fwrite(STDOUT, "Rule $id: $status\n");

        return $status === 'ok' ? 0 : 1;
    }

    public static function main(array $argv): int
    {
        try {
            $options = self::arguments($argv);
            if ($options['mode'] === 'help') {
                fwrite(STDOUT, "Usage: php fetchmail.php [--config PATH] [--check | --fix | --test ID | --check-dependencies | --check-config | --init-config [--run-dir PATH] [--postfixadmin-root PATH] [--legacy-config PATH | --no-import]]\n");

                return 0;
            }
            if ($options['mode'] === 'init-config') {
                self::initialize($options['config'], $options['legacy-config'], $options['no-import'], $options['postfixadmin-root'], $options['run-dir']);

                return 0;
            }
            if ($options['mode'] === 'fix') {
                self::repairDirectory(self::readConfig($options['config'])['run_dir']);
            }
            if (in_array($options['mode'], ['check', 'fix', 'check-dependencies'], true)) {
                return self::checkDependencies($options['config']);
            }
            $settings = self::loadConfig($options['config']);
            if ($options['mode'] === 'test') {
                return self::testRule($settings, $options['id']);
            }
            if ($options['mode'] === 'check-config') {
                if ($settings['oauth_file'] !== '' && !FetchmailTransport::hasGetmail6($settings['getmail_binary'])) {
                    throw new RuntimeException('getmail6 missing or not executable: ' . $settings['getmail_binary']);
                }
                (new FetchmailRepository($settings))->due(checkOnly: true);
                fwrite(STDOUT, "Configuration, database query and Fetchmail executable validated.\n");

                return 0;
            }

            return self::run($settings);
        } catch (\PDOException) {
            $message = 'Cannot query the Fetchmail table';
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        } catch (Throwable) {
            $message = 'Unexpected Fetchmail runner error';
        }
        openlog('fetchmail-all', LOG_PID, LOG_MAIL);
        syslog(LOG_ERR, $message);
        closelog();
        fwrite(STDERR, $message . "\n");

        return 1;
    }
}
