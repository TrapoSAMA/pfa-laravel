#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace PostfixAdmin\Fetchmail;

use PDO;
use RuntimeException;
use Throwable;

const DEFAULT_CONFIG = '/etc/postfixadmin/fetchmail.ini';
const LEGACY_CONFIG = '/etc/mail/postfixadmin/fetchmail.conf';
const LEGACY_OVERRIDE = '/etc/fetchmail-all/config';

const DEFAULTS = [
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

function arguments(array $argv): array
{
    $options = ['config' => DEFAULT_CONFIG, 'run-dir' => null, 'legacy-config' => null, 'postfixadmin-root' => null, 'no-import' => false, 'mode' => 'run'];
    for ($index = 1; $index < count($argv); ++$index) {
        $option = $argv[$index];
        if (in_array($option, ['--config', '--run-dir', '--legacy-config', '--postfixadmin-root'], true)) {
            $path = $argv[++$index] ?? '';
            if ($path === '' || str_starts_with($path, '--')) {
                throw new RuntimeException("Missing path for $option");
            }
            $options[substr($option, 2)] = $path;
        } elseif ($option === '--no-import') {
            $options['no-import'] = true;
        } elseif (in_array($option, ['--init-config', '--check-config', '--check-dependencies', '--help'], true) && $options['mode'] === 'run') {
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

function importLegacy(string $path): array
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
REGEX, $line, $matches, PREG_UNMATCHED_AS_NULL) && array_key_exists($matches[1], DEFAULTS)) {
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

function postfixAdminConfigDirectory(?string $explicit): ?string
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

function postfixAdminDatabase(string $root): array
{
    $directory = postfixAdminConfigDirectory($root);
    $file = $directory . '/config.inc.php';
    if (!is_readable($file) || !is_readable($directory . '/config.local.php')) {
        throw new RuntimeException('The service user cannot read the PostfixAdmin configuration at ' . $directory);
    }
    $previous = $GLOBALS['CONF'] ?? null;
    $hadPrevious = array_key_exists('CONF', $GLOBALS);
    ob_start();
    try {
        $configuration = (static function (string $file): mixed {
            global $CONF;
            $CONF = [];
            $directory = dirname($file);
            $root = dirname($directory);
            if (basename($directory) === 'pfa-config' && is_file($root . '/bootstrap/app.php')) {
                require_once $root . '/vendor/autoload.php';
                $application = require $root . '/bootstrap/app.php';
                $application->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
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
        'fetchmail_binary' => (string) ($configuration['fetchmail_binary'] ?? DEFAULTS['fetchmail_binary']),
        'oauth_file' => (string) ($configuration['fetchmail_oauth_file'] ?? ''),
        'getmail_binary' => (string) ($configuration['getmail_binary'] ?? DEFAULTS['getmail_binary']),
        'allowed_endpoints' => (string) ($configuration['fetchmail_allowed_endpoints'] ?? ''),
        'password_key_file' => (string) ($configuration['fetchmail_password_key_file'] ?? ''),
        'require_validation' => validationRequired($configuration['fetchmail_validation_enabled'] ?? false) ? 'YES' : 'NO',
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

function ensureRunDirectory(string $path): void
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

function initialize(string $destination, ?string $legacyOverride, bool $skipImport, ?string $root, ?string $runDir = null): void
{
    $directory = postfixAdminConfigDirectory($root);
    $settings = DEFAULTS;
    if ($directory !== null) {
        $database = postfixAdminDatabase($directory);
        $settings = array_diff_key($settings, $database);
        $settings['postfixadmin_root'] = $directory;
    }
    $sources = $skipImport ? [] : [LEGACY_CONFIG, $legacyOverride ?? LEGACY_OVERRIDE];
    foreach ($sources as $source) {
        if (file_exists($source) || is_link($source) || $source === $legacyOverride) {
            $settings = array_replace($settings, importLegacy($source));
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
    ensureRunDirectory($settings['run_dir']);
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

function readConfig(string $path): array
{
    $values = @parse_ini_file($path, false, INI_SCANNER_RAW);
    if ($values === false) {
        throw new RuntimeException("Cannot read or parse $path. Use --init-config to create it.");
    }
    foreach ($values as $key => $value) {
        if (!array_key_exists($key, DEFAULTS) || !is_string($value) || strpbrk($value, "\r\n\0") !== false) {
            throw new RuntimeException('Unknown or invalid INI setting: ' . $key);
        }
    }
    $root = $values['postfixadmin_root'] ?? '';
    $database = $root === '' ? [] : postfixAdminDatabase($root);

    return array_replace(DEFAULTS, $database, $values);
}

function loadConfig(string $path): array
{
    $settings = readConfig($path);
    validateConfig($settings);

    return $settings;
}

function validationRequired(mixed $value): bool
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

function validateConfig(array $settings): void
{
    validationRequired($settings['require_validation']);
    if ($settings['password_key_file'] !== '') {
        passwordKey($settings['password_key_file']);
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
        || ($settings['db_port'] !== '' && !validPort($settings['db_port']))) {
        throw new RuntimeException('Invalid database host, name or port');
    }
    ensureRunDirectory($settings['run_dir']);
    if (!hasFetchmailBinary($settings['fetchmail_binary'])) {
        throw new RuntimeException('Fetchmail executable missing or not executable: ' . $settings['fetchmail_binary']);
    }
    if (!function_exists('proc_open')) {
        throw new RuntimeException('The proc_open function is required to run Fetchmail');
    }

}

function hasFetchmailBinary(string $path): bool
{
    return str_starts_with($path, '/') && is_file($path) && is_executable($path);
}

function checkDependencies(string $path): int
{
    $settings = DEFAULTS;
    $configReady = false;
    if (file_exists($path) || is_link($path)) {
        try {
            $settings = readConfig($path);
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
        'Fetchmail executable: ' . $binary => hasFetchmailBinary($binary),
        'Process execution (proc_open)' => function_exists('proc_open'),
        'System logging (syslog)' => function_exists('openlog') && function_exists('syslog') && function_exists('closelog'),
        $configReady ? 'PDO driver: ' . ($driver ?? 'unsupported database type')
            : 'PDO driver (MySQL, PostgreSQL or SQLite)' => $configReady
                ? in_array($driver, $drivers, true)
                : array_intersect(['mysql', 'pgsql', 'sqlite'], $drivers) !== [],
    ];
    if ($settings['oauth_file'] !== '') {
        $checks['getmail6: ' . $settings['getmail_binary']] = hasGetmail6($settings['getmail_binary']);
    }
    if ($settings['oauth_file'] === '') {
        $optional = hasGetmail6($settings['getmail_binary']) ? 'OK' : 'MISSING';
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
        validateConfig($settings);
        (new Rules($settings))->due(checkOnly: true);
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

function validPort(string $port): bool
{
    return ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535;
}

final class Rules
{
    private readonly PDO $database;
    private readonly string $table;
    private readonly string $due;
    private readonly string $now;
    private readonly bool $requireValidation;

    public function __construct(array $settings)
    {
        $driver = match ($settings['db_type']) {
            'Pg' => 'pgsql',
            'mysql' => 'mysql',
            'SQLite' => 'sqlite',
        };
        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException("PDO driver unavailable: $driver");
        }
        $dsn = "$driver:";
        if ($driver === 'sqlite') {
            $dsn .= $settings['db_name'];
        } else {
            $dsn .= 'dbname=' . $settings['db_name'];
            $host = $settings['db_host'];
            if ($driver === 'mysql') {
                $dsn .= $settings['db_socket'] !== '' ? ';unix_socket=' . $settings['db_socket'] : ';host=' . ($host ?: 'localhost');
            } elseif ($host !== '') {
                $dsn .= ';host=' . $host;
            }
            if ($settings['db_port'] !== '') {
                $dsn .= ';port=' . $settings['db_port'];
            }
            if ($driver === 'mysql') {
                $dsn .= ';charset=utf8mb4';
            }
        }
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($driver === 'mysql' && filter_var($settings['db_use_ssl'], FILTER_VALIDATE_BOOL)) {
            $mysqlAttributePrefix = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::class . '::ATTR_' : PDO::class . '::MYSQL_ATTR_';
            foreach ([
                constant($mysqlAttributePrefix . 'SSL_KEY') => 'db_ssl_key',
                constant($mysqlAttributePrefix . 'SSL_CERT') => 'db_ssl_cert',
                constant($mysqlAttributePrefix . 'SSL_CA') => 'db_ssl_ca',
                constant($mysqlAttributePrefix . 'SSL_CAPATH') => 'db_ssl_ca_path',
                constant($mysqlAttributePrefix . 'SSL_CIPHER') => 'db_ssl_cipher',
            ] as $option => $key) {
                if ($settings[$key] !== '') {
                    $options[$option] = $settings[$key];
                }
            }
            $options[constant($mysqlAttributePrefix . 'SSL_VERIFY_SERVER_CERT')] = filter_var($settings['db_ssl_verify_server_cert'], FILTER_VALIDATE_BOOL);
        }
        try {
            $this->database = new PDO($dsn, $settings['db_username'], $settings['db_password'], $options);
        } catch (\PDOException) {
            throw new RuntimeException("Cannot connect to the $driver database");
        }
        // The identifier is validated by loadConfig. Preserve the legacy unquoted table lookup.
        $this->table = $settings['db_table'];
        $this->requireValidation = validationRequired($settings['require_validation']);
        [$this->due, $this->now] = match ($driver) {
            'pgsql' => ["active = 't' AND EXTRACT(EPOCH FROM (now() - CAST(date AS timestamptz)))", 'now()'],
            'mysql' => ['active = 1 AND unix_timestamp(now()) - unix_timestamp(date)', 'now()'],
            'sqlite' => ["active = 1 AND strftime('%s', 'now') - strftime('%s', date)", "datetime('now')"],
        };
    }

    public function due(bool $checkOnly = false, ?int $id = null): array
    {
        $query = "SELECT id, mailbox, src_server, src_user, src_password, src_folder, fetchall, keep,
                  protocol, mda, extra_options, usessl, sslcertck, sslcertpath, sslfingerprint, src_port,
                  returned_text" . ($this->requireValidation ? ', validation_state' : '') . "
                  FROM {$this->table} WHERE {$this->due} > poll_time * 60";
        if ($this->requireValidation) {
            $query .= " AND validation_state LIKE 'ok:%'";
        }
        if ($id !== null) {
            $statement = $this->database->prepare($query . ' AND id = :id');
            $statement->execute(['id' => $id]);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($checkOnly) {
            $query .= ' AND 1 = 0';
        }

        return $this->database->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recordAttempt(int $id, string $output, int $status, ?string $validationState): void
    {
        $sql = "UPDATE {$this->table} SET returned_text = :output, date = {$this->now}";
        $values = ['output' => $output, 'id' => $id];
        if ($this->requireValidation && $status === 3 && $validationState !== null) {
            // Authentication was revoked since the last successful validation.
            $sql .= ', active = FALSE, validation_state = :failed_state WHERE id = :id AND validation_state = :previous_state';
            $values['failed_state'] = (str_starts_with($output, 'OAuth authorization required') ? 'oauth_retry:' : 'auth:') . bin2hex(random_bytes(16));
            $values['previous_state'] = $validationState;
        } else {
            $sql .= ' WHERE id = :id';
        }
        $this->database->prepare($sql)->execute($values);
    }
}

function quoteValue(string $value): string
{
    if (strpbrk($value, "\r\n\0") !== false) {
        throw new RuntimeException('A rule contains an invalid control character');
    }

    // Numeric escapes keep quotes out of the Fetchmail lexer delimiters.
    return '"' . strtr($value, ['\\' => '\x5c', '"' => '\x22']) . '"';
}

function enabled(mixed $value): bool
{
    return in_array($value, [true, 1, '1', 't', 'true'], true);
}

function destinationAllowed(array $rule, string $allowedEndpoints): bool
{
    $server = strtolower((string) ($rule['src_server'] ?? ''));
    $port = (string) ($rule['src_port'] ?? '');
    if (!preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/', $server) || !validPort($port)) {
        return false;
    }

    return in_array($server . ':' . (int) $port, array_map('trim', explode(',', strtolower($allowedEndpoints))), true);
}

function passwordKey(string $path): string
{
    if (!extension_loaded('sodium')) {
        throw new RuntimeException('Fetchmail password encryption requires PHP sodium');
    }
    $key = str_starts_with($path, '/') && is_file($path) ? @file_get_contents($path, length: 33) : false;
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Fetchmail requires a readable 32-byte password key file');
    }

    return $key;
}

function encodePassword(string $password, string $keyFile): string
{
    $key = passwordKey($keyFile);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $encoded = 'enc:v1:' . base64_encode($nonce . sodium_crypto_secretbox($password, $nonce, $key));
    if (strlen($encoded) > 255) {
        throw new RuntimeException('Encrypted Fetchmail password exceeds the database field limit');
    }

    return $encoded;
}

function decodePassword(string $stored, string $keyFile): string
{
    if (!str_starts_with($stored, 'enc:v1:')) {
        $password = base64_decode($stored, true);
    } else {
        $key = passwordKey($keyFile);
        $payload = base64_decode(substr($stored, 7), true);
        if ($payload === false || strlen($payload) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Invalid encrypted Fetchmail password');
        }
        $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $password = sodium_crypto_secretbox_open(substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
    }
    if ($password === false) {
        throw new RuntimeException('Cannot decode Fetchmail password');
    }

    return $password;
}

function fetchmailConfig(array $rule, array $settings, string $password): string
{
    $protocol = strtoupper((string) $rule['protocol']);
    if (!preg_match('/^[A-Z0-9-]+$/D', $protocol)) {
        throw new RuntimeException('Invalid protocol');
    }
    $port = (string) $rule['src_port'];
    $poll = 'poll ' . quoteValue((string) $rule['src_server']) . " with proto $protocol";
    if ($port !== '' && $port !== '0') {
        if (!validPort($port)) {
            throw new RuntimeException('Invalid source port');
        }
        $poll .= " service $port";
    }
    $user = 'user ' . quoteValue((string) $rule['src_user']) . ' there with password ' . quoteValue($password);
    if ($rule['src_folder'] !== null && $rule['src_folder'] !== '') {
        $user .= ' folder ' . quoteValue((string) $rule['src_folder']);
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
        $user .= ' mda ' . quoteValue($command);
    } elseif (!empty($rule['mda'])) {
        $user .= ' mda ' . $rule['mda'];
    }
    $user .= ' is ' . quoteValue($mailbox) . ' here';
    foreach (['keep' => 'keep', 'fetchall' => 'fetchall', 'usessl' => 'ssl', 'sslcertck' => 'sslcertck'] as $column => $flag) {
        if (enabled($rule[$column])) {
            $user .= " $flag";
        }
    }
    if (enabled($rule['sslcertck']) && !empty($rule['sslcertpath'])) {
        $user .= ' sslcertpath ' . quoteValue((string) $rule['sslcertpath']);
    }
    if (!empty($rule['sslfingerprint'])) {
        $user .= ' sslfingerprint ' . quoteValue((string) $rule['sslfingerprint']);
    }
    if (!empty($rule['extra_options'])) {
        $user .= ' ' . $rule['extra_options'];
    }

    return "set postmaster \"postmaster\"\nset nobouncemail\nset no spambounce\nset properties \"\"\nset syslog\n\n"
        . "$poll\n\t$user\n";
}

function runFetchmail(array $settings, string $configuration): array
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

function hasGetmail6(string $path): bool
{
    if (!hasFetchmailBinary($path) || !function_exists('proc_open')) {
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

function oauthProvider(array $rule): ?string
{
    if (strtoupper($rule['protocol'] ?? '') !== 'IMAP' || !enabled($rule['usessl'] ?? false)
        || (string) ($rule['src_port'] ?? '') !== '993') {
        return null;
    }

    return match (strtolower($rule['src_server'] ?? '')) {
        'imap.gmail.com', 'imap.googlemail.com' => 'google',
        'outlook.office365.com' => 'microsoft',
        default => null,
    };
}

function oauthSettings(string $file, string $provider): array
{
    if (!str_starts_with($file, '/')) {
        throw new RuntimeException('An absolute OAuth configuration path is required');
    }
    $config = json_decode((string) @file_get_contents($file), true);
    $client = $config[$provider] ?? [];
    $dir = $config['token_dir'] ?? '';
    if (!is_string($dir) || !str_starts_with($dir, '/') || !is_dir($dir) || !is_writable($dir)
        || !is_string($client['client_id'] ?? null) || empty($client['client_id'])
        || !is_string($client['client_secret'] ?? null) || empty($client['client_secret'])
        || !is_string($config['callback'] ?? null) || !str_starts_with($config['callback'], 'https://')) {
        throw new RuntimeException('Check the Fetchmail OAuth configuration');
    }

    return [
        'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'],
        'callback' => $config['callback'], 'token_dir' => $dir,
        'token' => $provider === 'google' ? 'https://oauth2.googleapis.com/token'
            : 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
    ];
}

function oauthPath(array $client, array $rule): string
{
    if (!preg_match('/^oauth:[a-f0-9]{48}$/D', $rule['src_password'])) {
        throw new RuntimeException('OAuth authorization required');
    }

    return $client['token_dir'] . '/' . substr($rule['src_password'], 6);
}

function storeRefresh(array $client, array $rule, string $key, string $refresh): void
{
    $path = oauthPath($client, $rule);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $data = json_encode([$rule['id'], $rule['src_server'], $rule['src_user'], $rule['mailbox'], $refresh], JSON_THROW_ON_ERROR);
    $blob = $nonce . sodium_crypto_secretbox($data, $nonce, $key);
    $tmp = $path . '.' . bin2hex(random_bytes(12));
    if (@file_put_contents($tmp, $blob) !== strlen($blob) || !@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot store OAuth credentials');
    }
}

function readRefresh(array $client, array $rule, string $key): string
{
    $blob = (string) @file_get_contents(oauthPath($client, $rule));
    $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    $data = strlen($blob) > $n ? sodium_crypto_secretbox_open(substr($blob, $n), substr($blob, 0, $n), $key) : false;
    $saved = json_decode((string) $data, true);
    if (!$saved || (string) $saved[0] !== (string) $rule['id'] || $saved[1] !== $rule['src_server']
        || $saved[2] !== $rule['src_user'] || $saved[3] !== $rule['mailbox']) {
        throw new RuntimeException('OAuth authorization required');
    }

    return $saved[4];
}

function getmailConfig(array $rule, array $settings, string $tokenPath): string
{
    $folder = ($rule['src_folder'] ?? '') ?: 'INBOX';
    $address = '/^[a-z0-9_.+][a-z0-9_.+-]*@[a-z0-9.-]+$/iD';
    $dovecot = ($rule['mda'] ?? '') === 'dovecot';
    $delivery = $dovecot ? $settings['dovecot_deliver'] : '/usr/sbin/sendmail';
    if (!oauthProvider($rule) || !preg_match($address, $rule['src_user']) || !preg_match($address, $rule['mailbox'])
        || !preg_match('~^[a-zA-Z0-9_./ -]+$~D', $folder) || !preg_match('~^/[a-zA-Z0-9_./-]+$~D', $tokenPath)
        || !preg_match('~^/[a-zA-Z0-9_./-]+$~D', $delivery) || !empty($rule['extra_options'])
        || !in_array($rule['mda'] ?? '', ['', 'dovecot'], true) || !empty($rule['sslfingerprint']) || !empty($rule['sslcertpath'])) {
        throw new RuntimeException('Unsupported OAuth rule settings');
    }
    $arg = $dovecot ? '-d' : '--';
    $delete = enabled($rule['keep']) ? 'false' : 'true';
    $search = enabled($rule['fetchall']) ? '' : "imap_search = UNSEEN\n";
    $all = enabled($rule['fetchall']) ? 'true' : 'false';

    return "[retriever]\ntype = SimpleIMAPSSLRetriever\nserver = {$rule['src_server']}\nport = 993\n"
        . "username = {$rule['src_user']}\nuse_xoauth2 = true\npassword_command = ('/bin/cat', '$tokenPath')\n"
        . "ca_certs = /etc/ssl/certs/ca-certificates.crt\nmailboxes = ('$folder',)\n"
        . $search . "[destination]\ntype = MDA_external\npath = $delivery\narguments = ('$arg', '{$rule['mailbox']}')\n"
        . "[options]\nread_all = $all\ndelete = $delete\n";
}

function pollOAuth(array $settings, array $rule): array
{
    if (!hasGetmail6($settings['getmail_binary'])) {
        return ['getmail6 missing or not executable', 2];
    }
    $provider = oauthProvider($rule);
    if (!$provider || !str_starts_with($rule['validation_state'] ?? '', 'ok:') || !$settings['oauth_file']
        || !function_exists('curl_init')) {
        return ['Check OAuth configuration and validation', 2];
    }
    $client = oauthSettings($settings['oauth_file'], $provider);
    $key = passwordKey($settings['password_key_file']);
    $refresh = readRefresh($client, $rule, $key);
    $dir = $settings['run_dir'] . '/getmail-' . (int) $rule['id'] . '-' . substr(hash('sha256', $rule['src_server'] . ':' . $rule['src_user']), 0, 16);
    if (!is_dir($dir) && !@mkdir($dir, 0700)) {
        throw new RuntimeException('Cannot create getmail state directory');
    }
    if (is_link($dir) || (fileperms($dir) & 0077) !== 0) {
        throw new RuntimeException('getmail state directory must be private');
    }
    $token = $dir . '/' . bin2hex(random_bytes(16));
    $configuration = getmailConfig($rule, $settings, $token);
    $curl = curl_init($client['token']);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
            'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'],
        ]),
    ]);
    $response = json_decode((string) curl_exec($curl), true);
    if (($response['error'] ?? '') === 'invalid_grant') {
        @unlink(oauthPath($client, $rule));
        return ['OAuth authorization required', 3];
    }
    $access = $response['access_token'] ?? null;
    if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || !is_string($access) || $access === '') {
        return ['OAuth renewal failed', 2];
    }
    if (is_string($response['refresh_token'] ?? null) && $response['refresh_token'] !== '') {
        storeRefresh($client, $rule, $key, $response['refresh_token']);
    }
    return deliverOAuth($settings['getmail_binary'], $dir, $token, $configuration, $access);
}

function deliverOAuth(string $binary, string $dir, string $token, string $configuration, #[\SensitiveParameter] string $access): array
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

function run(array $settings): int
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
        $rules = new Rules($settings);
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
                if (!destinationAllowed($rule, $settings['allowed_endpoints']) || !empty($rule['extra_options'])
                    || !in_array($rule['mda'], [null, '', 'dovecot'], true)) {
                    throw new RuntimeException('Fetchmail destination or execution options are not authorized');
                }
                if (str_starts_with((string) $rule['src_password'], 'oauth:')) {
                    [$output, $status] = pollOAuth($settings, $rule);
                    $rules->recordAttempt($id, $output, $status, $rule['validation_state'] ?? null);
                    if ($status !== 0) {
                        $result = 1;
                        syslog(LOG_ERR, "Rule $id: $output");
                        fwrite(STDERR, "Rule $id: $output\n");
                    }
                    continue;
                }
                $password = decodePassword((string) $rule['src_password'], $settings['password_key_file']);
                [$output, $status] = runFetchmail($settings, fetchmailConfig($rule, $settings, $password));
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

function main(array $argv): int
{
    try {
        $options = arguments($argv);
        if ($options['mode'] === 'help') {
            fwrite(STDOUT, "Usage: php fetchmail.php [--config PATH] [--check-dependencies | --check-config | --init-config [--run-dir PATH] [--postfixadmin-root PATH] [--legacy-config PATH | --no-import]]\n");

            return 0;
        }
        if ($options['mode'] === 'init-config') {
            initialize($options['config'], $options['legacy-config'], $options['no-import'], $options['postfixadmin-root'], $options['run-dir']);

            return 0;
        }
        if ($options['mode'] === 'check-dependencies') {
            return checkDependencies($options['config']);
        }
        $settings = loadConfig($options['config']);
        if ($options['mode'] === 'check-config') {
            if ($settings['oauth_file'] !== '' && !hasGetmail6($settings['getmail_binary'])) {
                throw new RuntimeException('getmail6 missing or not executable: ' . $settings['getmail_binary']);
            }
            (new Rules($settings))->due(checkOnly: true);
            fwrite(STDOUT, "Configuration, database query and Fetchmail executable validated.\n");

            return 0;
        }

        return run($settings);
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

const CONNECTION_FIELDS = [
    'mailbox', 'src_server', 'src_port', 'src_auth', 'src_user', 'src_password', 'src_folder',
    'protocol', 'usessl', 'sslcertck', 'sslcertpath', 'sslfingerprint', 'extra_options',
];

function connectionChanged(array $current, array $input): bool
{
    foreach (CONNECTION_FIELDS as $key) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $value = $input[$key];
        $previous = $current[$key] ?? null;
        $same = match ($key) {
            'usessl', 'sslcertck' => enabled($value) === enabled($previous),
            'src_port' => (int) $value === (int) $previous,
            default => (string) $value === (string) $previous,
        };
        if (!$same) {
            return true;
        }
    }

    return false;
}

function pendingValidation(): string
{
    return 'pending:' . bin2hex(random_bytes(16));
}

const VALIDATION_OUTCOMES = ['ok', 'getmail_missing', 'oauth_config', 'oauth_retry', 'auth', 'app_password', 'web_login', 'tls', 'network', 'dns', 'refused', 'unreachable', 'protocol', 'server', 'unsupported', 'timeout', 'error'];

function validationLabel(string $state): string
{
    $status = explode(':', $state, 2)[0];

    return 'pFetchmail_validation_' . (in_array($status, VALIDATION_OUTCOMES, true) ? $status : 'pending');
}

function validationExitCode(string $state): ?string
{
    $pieces = explode(':', $state, 3);

    return count($pieces) === 3 && ctype_digit($pieces[1]) ? $pieces[1] : null;
}

function classifyValidationFailure(int $code, string $diagnostic): string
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

function checkConnection(array $rule, string $binary, string $allowedEndpoints, string $keyFile): string
{
    if (!destinationAllowed($rule, $allowedEndpoints)
        || !in_array(strtoupper((string) $rule['protocol']), ['IMAP', 'POP3'], true)
        || !in_array(strtolower((string) ($rule['src_auth'] ?? '')), ['', 'password', 'any'], true)
        || !empty($rule['extra_options'])
        || !in_array($rule['mda'] ?? null, [null, '', 'dovecot'], true)
        || (strtoupper((string) $rule['protocol']) === 'POP3' && !empty($rule['src_folder']))) {
        return 'unsupported';
    }
    if (!hasFetchmailBinary($binary) || !function_exists('proc_open')) {
        return 'error';
    }
    try {
        $password = decodePassword((string) $rule['src_password'], $keyFile);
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
        $configuration = fetchmailConfig($rule, DEFAULTS, $password);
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
        return classifyValidationFailure($code, $diagnostic);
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

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(main($argv));
}
