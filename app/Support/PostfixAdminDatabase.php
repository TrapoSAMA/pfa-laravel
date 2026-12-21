<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\SQLiteConnection;
use PDO;
use RuntimeException;

final class PostfixAdminDatabase
{
    public function __construct(private readonly ?string $connectionName = null) {}

    private ?Connection $connection = null;

    /**
     * @param  list<string>  $columns
     * @param  array<string, array{not_in_db: int, display_in_list: int, display_in_form: int, extrafrom: string, select: string}>  $fields
     */
    public function projectFields(string $table, array $columns, Builder $query, array $fields): Builder
    {
        foreach ($fields as $key => $field) {
            if ($field['not_in_db'] || (! $field['display_in_list'] && ! $field['display_in_form'])) {
                continue;
            }

            // SQL fragments come from the installation's PHP callback.
            if ($field['extrafrom'] !== '') {
                $from ??= table_by_key($table);
                $from .= ' '.$field['extrafrom'];
            }
            if ($field['select'] !== '') {
                $columns = array_values(array_diff($columns, [$key]));
                /** @var literal-string $select */
                $select = $field['select'];
                $query->selectRaw($select);
            } else {
                $columns[] = $key;
            }
        }
        if (isset($from)) {
            /** @var literal-string&non-falsy-string $from */
            $query->from(new Expression($from));
        }

        return $query->addSelect(array_values(array_unique($columns)));
    }

    public function table(string $key): Builder
    {
        $connection = $this->connection();

        // The configured PFA table name already includes mapping, prefix and engine quoting.
        /** @var literal-string $table */
        $table = table_by_key($key);

        return $connection->table(new Expression($table));
    }

    public function connection(): Connection
    {
        if ($this->connection === null) {
            $pdo = db_connect();
            $config = $this->connectionName === null ? [] : ['name' => $this->connectionName];
            $this->connection = match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
                'mysql' => new MySqlConnection($pdo, config: $config),
                'pgsql' => new PostgresConnection($pdo, config: $config),
                'sqlite' => new SQLiteConnection($pdo, config: $config),
                default => throw new RuntimeException('Unsupported Postfix Admin database driver.'),
            };
        }

        return $this->connection;
    }
}
