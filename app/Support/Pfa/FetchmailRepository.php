<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use PDO;
use RuntimeException;

final class FetchmailRepository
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
        $this->requireValidation = FetchmailRunner::validationRequired($settings['require_validation']);
        [$this->due, $this->now] = match ($driver) {
            'pgsql' => ["active = 't' AND EXTRACT(EPOCH FROM (now() - CAST(date AS timestamptz)))", 'now()'],
            'mysql' => ['active = 1 AND unix_timestamp(now()) - unix_timestamp(date)', 'now()'],
            'sqlite' => ["active = 1 AND strftime('%s', 'now') - strftime('%s', date)", "datetime('now')"],
        };
    }

    public function forConnectionTest(int $id): array
    {
        $query = "SELECT id, mailbox, src_server, src_user, src_password, src_folder, src_port,
            src_auth, protocol, usessl, sslcertck, sslcertpath, sslfingerprint, mda, extra_options, keep, fetchall
            FROM {$this->table} WHERE id = :id";
        $statement = $this->database->prepare($query);
        $statement->execute(['id' => $id]);

        return $statement->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException("Unknown Fetchmail rule: $id");
    }

    public function due(bool $checkOnly = false, ?int $id = null): array
    {
        $query = "SELECT id, mailbox, src_server, src_user, src_password, src_folder, fetchall, keep,
                  protocol, mda, extra_options, usessl, sslcertck, sslcertpath, sslfingerprint, src_port,
                  returned_text" . ($this->requireValidation ? ', validation_state' : '') . "
                  FROM {$this->table} WHERE {$this->due} >= poll_time * 60";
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
