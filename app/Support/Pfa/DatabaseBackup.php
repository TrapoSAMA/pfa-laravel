<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use PDO;
use RuntimeException;

final class DatabaseBackup
{
    private const TABLES = [
        'admin', 'admin_preferences', 'config', 'domain', 'domain_admins', 'alias_domain', 'alias',
        'broadcast_job', 'broadcast_job_domain', 'broadcast_recipient',
        'dkim', 'dkim_signing', 'fetchmail', 'log', 'mailbox', 'mailbox_app_password',
        'quota', 'quota2', 'totp_exception_address', 'vacation', 'vacation_notification',
    ];

    /** @return list<string> */
    private function tables(): array
    {
        $revision = check_db_version(false);
        $tables = $revision >= 1861 ? [...self::TABLES, 'admin_api_tokens'] : self::TABLES;
        if ($revision >= 1864) {
            array_splice($tables, array_search('alias', $tables, true), 1, ['alias_base', 'alias_destination', 'alias']);
        }

        return $tables;
    }

    public static function enabled(): bool
    {
        return Config::bool('backup') && (db_mysql() || db_pgsql());
    }

    /**
     * The caller must authorize a global administrator.
     *
     * @param resource $file
     */
    public function dump($file): void
    {
        if (! self::enabled()) {
            throw new RuntimeException('Database backup is unavailable.');
        }
        if (db_pgsql()) {
            $this->postgres(db_connect(), $file);
            return;
        }
        $this->writeDump(db_connect(), $file, (string) config('postfixadmin.version'));
    }

    /** @param resource $file */
    private function postgres(PDO $db, $file): void
    {
        $command = ['pg_dump', '--no-password', '--no-owner', '--no-privileges', '--strict-names', '--encoding=UTF8'];
        $lookup = $db->prepare('SELECT n.nspname, c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = to_regclass(?)');
        foreach ($this->tables() as $key) {
            $lookup->execute([table_by_key($key)]);
            $row = $lookup->fetch(PDO::FETCH_NUM);
            if (! $row) {
                throw new RuntimeException('Missing PostgreSQL backup table.');
            }
            // Quote identifiers literally so pg_dump cannot expand a table pattern.
            $pattern = '"'.str_replace('"', '""', $row[0]).'"."'.str_replace('"', '""', $row[1]).'"';
            $command[] = '--table='.$pattern;
            if ($key === 'admin_api_tokens') {
                $command[] = '--exclude-table-data='.$pattern;
            }
        }

        // Table-only dumps omit the functions required by the quota triggers.
        $functions = $db->prepare("SELECT DISTINCT pg_get_functiondef(tgfoid) FROM pg_trigger
            WHERE tgrelid IN (to_regclass(?), to_regclass(?)) AND NOT tgisinternal");
        $functions->execute([table_by_key('quota'), table_by_key('quota2')]);
        foreach ($functions->fetchAll(PDO::FETCH_COLUMN) as $definition) {
            $this->write($file, $definition.";\n");
        }

        $env = [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'PGHOST' => Config::read_string('database_host'),
            'PGDATABASE' => Config::read_string('database_name'),
            'PGUSER' => Config::read_string('database_user'),
            'PGPASSWORD' => Config::read_string('database_password'),
            'PGPORT' => Config::has('database_port') ? (string) Config::read('database_port') : (getenv('PGPORT') ?: '5432'),
        ];
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => $file, 2 => ['file', '/dev/null', 'w']];
        if (! function_exists('proc_open')) {
            throw new RuntimeException('PostgreSQL export requires proc_open.');
        }
        $process = proc_open($command, $descriptors, $pipes, null, $env);
        if (! is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('PostgreSQL export failed. Check pg_dump availability, version and permissions.');
        }
    }

    /** @param resource $file */
    private function writeDump(PDO $db, $file, string $version): void
    {
        $this->write($file, "-- Postfix Admin $version\n-- Date: ".date(DATE_ATOM)."\n\n");
        $tables = array_map('table_by_key', $this->tables());

        $view = in_array(table_by_key('alias_base'), $tables, true) ? table_by_key('alias') : null;
        foreach ($tables as $table) {
            if ($table === $view) {
                // Avoid exporting an installation-specific DEFINER or database qualifier.
                $this->write($file, AliasDestinations::compatibilityView($table).";\n\n");
                continue;
            }
            $statement = $db->query("SHOW CREATE TABLE $table");
            $schema = $statement === false ? false : $statement->fetch(PDO::FETCH_NUM);
            if (! isset($schema[1])) {
                throw new RuntimeException('Could not read backup table metadata.');
            }
            $this->write($file, $schema[1].";\n\n");
        }

        foreach ($tables as $table) {
            if ($table === table_by_key('admin_api_tokens') || $table === $view) {
                continue;
            }
            $rows = $db->query("SELECT * FROM $table");
            if ($rows === false) {
                throw new RuntimeException('Could not read backup table rows.');
            }

            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $columns = array_map(static fn (string $column): string => '`'.str_replace('`', '``', $column).'`', array_keys($row));
                $values = array_map(static function ($value) use ($db): string {
                    if ($value === null) {
                        return 'NULL';
                    }
                    $quoted = $db->quote((string) $value);
                    if ($quoted === false) {
                        throw new RuntimeException('Could not quote a backup field.');
                    }

                    return $quoted;
                }, array_values($row));

                $this->write($file, "INSERT INTO $table (".implode(', ', $columns).') VALUES ('.implode(', ', $values).");\n");
            }
        }
    }

    /** @param resource $file */
    private function write($file, string $bytes): void
    {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the temporary backup file.');
        }
    }
}
