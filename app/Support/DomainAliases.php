<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\Config;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use PDO;
use RuntimeException;

/** @phpstan-import-type Field from DomainAliasFields */
final class DomainAliases
{
    private ?Connection $connection = null;

    /**
     * @param  list<string>  $domains
     * @return array<string, Field>
     */
    public function fields(array $domains, bool $new = false): array
    {
        [$sources, $targets] = $this->options($domains);

        return DomainAliasFields::make($new, $sources, $targets);
    }

    /**
     * @param  list<string>  $domains
     * @return array<string, Field>
     */
    public function listFields(array $domains): array
    {
        $fields = DomainAliasFields::hasHook() ? $this->fields($domains) : DomainAliasFields::make();

        return array_filter($fields, static fn (array $field): bool => $field['display_in_list'] && trim($field['label']) !== '' && $field['type'] !== 'pass');
    }

    /**
     * @param  list<string>  $domains
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     */
    public function filteredList(array $domains, array $search, array $modes): Builder
    {
        $query = $this->scoped($domains);
        $fields = DomainAliasFields::hasHook() ? $this->fields($domains) : DomainAliasFields::make();
        if (DomainAliasFields::hasHook()) {
            $query = $this->connection()->query()->fromSub($this->customProjection($query, $fields), 'domain_aliases');
        }
        $query->orderBy('alias_domain');
        if (isset($search['_'])) {
            $pattern = '%'.$search['_'].'%';
            $query->where(fn (Builder $query) => $query
                ->where('alias_domain', 'like', $pattern)->orWhere('target_domain', 'like', $pattern));
        }

        $searchable = array_filter($fields, static fn (array $field): bool => ($field['display_in_form'] || $field['display_in_list']) && ! $field['not_in_db'] && $field['type'] !== 'pass');
        foreach (array_intersect_key($search, $searchable) as $field => $value) {
            $mode = $modes[$field] ?? '=';
            switch ($mode) {
                case 'NULL':
                    $query->whereNull($field);
                    break;
                case 'NOTNULL':
                    $query->whereNotNull($field);
                    break;
                case 'CONT':
                case 'LIKE':
                    $query->where($field, 'like', $mode === 'CONT' ? '%'.$value.'%' : $value);
                    break;
                default:
                    abort_unless(in_array($mode, ['=', '!=', '<>', '<', '>', '<=', '>='], true), 400);
                    $query->where($field, $mode, $fields[$field]['type'] === 'bool' ? (bool) $value : $value);
            }
        }

        return $query;
    }

    /** @return list<string> */
    public function listPages(Builder $query): array
    {
        // Reuse the existing page labels and boundary calculation on the scoped query.
        $sql = (clone $query)->reorder()->toSql();

        /** @var list<string> $pages */
        $pages = create_page_browser('alias_domain', "FROM ($sql) AS domain_aliases ORDER BY alias_domain", $query->getBindings());

        return $pages;
    }

    /**
     * @param  array<string, Field>  $fields
     * @return array<string, array<string, mixed>>
     */
    public function listRows(Builder $query, array $fields = []): array
    {
        if ($fields === []) {
            $fields = DomainAliasFields::make();
        }
        $dates = [];
        $query->select('*');
        foreach ($fields as $key => $field) {
            if ($field['type'] !== 'ts' || $field['not_in_db'] || ! $field['display_in_list']) {
                continue;
            }
            $dates[] = $key;
            $column = $query->getGrammar()->wrap($key);
            $alias = $query->getGrammar()->wrap('_display_'.$key);
            $expression = match ($this->connection()->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME)) {
                'pgsql' => "TO_CHAR($column, ?)",
                'sqlite' => "strftime(?, $column)",
                default => "DATE_FORMAT($column, ?)",
            };
            $format = Config::lang(db_pgsql() ? 'dateformat_pgsql' : 'dateformat_mysql');
            /** @var literal-string $sql */
            $sql = "$expression AS $alias";
            $query->selectRaw($sql, [$format]);
        }

        $rows = [];
        foreach ($query->get() as $record) {
            $row = $this->displayRow((array) $record, $fields);
            foreach ($dates as $key) {
                $row[$key] = $row['_display_'.$key];
            }
            $rows[$record->alias_domain] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, Field>  $fields
     * @return array<string, mixed>
     */
    private function displayRow(array $row, array $fields = []): array
    {
        foreach (['active' => ['type' => 'bool']] + $fields as $key => $field) {
            if ($field['type'] === 'bool' && array_key_exists($key, $row)) {
                $row[$key] = (int) in_array($row[$key], [1, '1', true, 't'], true);
                $row['_'.$key] = Config::lang($row[$key] ? 'YES' : 'NO');
            }
        }
        $row += ['_can_edit' => 1, '_can_delete' => 1];

        return $row;
    }

    /**
     * @param  list<string>  $domains
     * @return array<string, array<string, mixed>>
     */
    public function rows(array $domains, ?string $domain = null): array
    {
        $query = $this->scoped($domains)->orderBy('alias_domain');
        if ($domain !== null) {
            $query->where(fn (Builder $query) => $query
                ->where('alias_domain', $domain)->orWhere('target_domain', $domain));
        }

        $rows = [];
        $outgoing = [];
        $fields = DomainAliasFields::hasHook() ? $this->fields($domains) : [];
        if ($fields !== []) {
            $this->customProjection($query, $fields);
        }
        foreach ($query->get() as $record) {
            $row = $this->displayRow((array) $record, $fields);
            if ($row['alias_domain'] === $domain) {
                $outgoing[$record->alias_domain] = $row;
            } else {
                $rows[$record->alias_domain] = $row;
            }
        }

        // The selected domain's outgoing alias precedes the aliases pointing to it.
        return $outgoing + $rows;
    }

    /** @param list<string> $domains */
    public function hasTarget(array $domains, string $domain): bool
    {
        return $this->scoped($domains)->where('target_domain', $domain)->exists();
    }

    /**
     * @param  list<string>  $domains
     * @return array<string, mixed>|null
     */
    public function find(array $domains, string $id): ?array
    {
        $query = $this->scoped($domains)->where('alias_domain', strtolower($id));
        $fields = DomainAliasFields::hasHook() ? $this->fields($domains) : [];
        if ($fields !== []) {
            $this->customProjection($query, $fields);
        }
        $record = $query->first();

        return $record === null ? null : $this->displayRow((array) $record, $fields);
    }

    /**
     * @param  list<string>  $domains
     * @return array{list<string>, list<string>}
     */
    public function options(array $domains): array
    {
        /** @var array<string, string> $aliases */
        $aliases = $this->scoped($domains)->pluck('target_domain', 'alias_domain')->all();
        $targets = array_values(array_diff($domains, array_keys($aliases)));
        $sources = array_values(array_diff($targets, $aliases));
        if (count($sources) === 1) {
            $targets = array_values(array_diff($targets, $sources));
        }

        return [$sources, $targets];
    }

    /**
     * @param  list<string>  $domains
     * @param  array<string, string|int>  $values
     * @param  array<string, scalar|null>  $defaults
     * @return array{array<string, string>, array<array-key, string>}
     */
    public function save(array $domains, ?string $id, array $values, array $defaults = []): array
    {
        $new = $id === null;
        $id = strtolower($id ?? (string) ($values['alias_domain'] ?? ''));
        unset($values['alias_domain']);
        try {
            $errors = $this->connection()->transaction(function () use ($domains, $id, $values, $new, $defaults): array {
                // Serialize changes that share an endpoint, even when the alias row is new.
                $target = $values['target_domain'] ?? $defaults['target_domain'] ?? $id;
                $endpoints = array_intersect($domains, [$id, $target]);
                $this->table('domain')->whereIn('domain', $endpoints)->orderBy('domain')->lockForUpdate()->get(['domain']);

                $alias = $this->scoped($domains)->where('alias_domain', $id);
                $exists = (clone $alias)->lockForUpdate()->first(['alias_domain']) !== null;
                if ($exists === $new) {
                    return ['alias_domain' => Config::lang($new ? 'alias_domain_already_exists' : 'alias_domain_does_not_exist')];
                }

                if (! $new && DomainAliasFields::hasHook() && empty(($this->find($domains, $id) ?? [])['_can_edit'])) {
                    return [Config::lang_f('edit_not_allowed', $id)];
                }
                $fields = $this->fields($domains, $new);
                $values = $this->fieldValues($fields, $new, $values, $defaults);
                $errors = $this->validationErrors($domains, $id, $new, $values, $fields);
                if ($errors !== []) {
                    return $errors;
                }
                foreach ($values as $key => $value) {
                    $field = $fields[$key];
                    if ($field['not_in_db'] || $field['dont_write_to_db'] || in_array($field['type'], ['quot', 'vnum', 'vtxt'], true)) {
                        unset($values[$key]);

                        continue;
                    }

                    $values[$key] = match ($field['type']) {
                        'bool' => (int) $value,
                        'b64p' => base64_encode((string) $value),
                        'pass' => pacrypt((string) $value),
                        default => $value,
                    };
                }

                $timestamp = $this->connection()->raw('CURRENT_TIMESTAMP');
                $values['modified'] = $timestamp;
                if ($new) {
                    $this->table('alias_domain')->insert($values + ['alias_domain' => $id, 'created' => $timestamp]);
                } else {
                    $alias->update($values);
                }

                return [];
            }, 3);
        } catch (QueryException $error) {
            report($error);

            return [[], [Config::lang_f($new ? 'alias_domain_create_failed' : 'alias_domain_change_failed', $id)]];
        }

        if ($errors !== []) {
            return [[], $errors];
        }

        db_log($id, $new ? 'create_alias_domain' : 'edit_alias_domain', $id);

        return [['success' => Config::lang_f($new ? 'pCreate_alias_domain_success' : 'alias_domain_changed', $id)], []];
    }

    /**
     * @param  list<string>  $domains
     * @param  array<string, scalar|null>  $values
     * @param  array<string, Field>|null  $fields
     * @return array<array-key, string>
     */
    public function validationErrors(array $domains, string $id, bool $new, array $values, ?array $fields = null): array
    {
        $fields ??= $this->fields($domains, $new);
        $values = $this->fieldValues($fields, $new, $values);
        if ($new) {
            $values['alias_domain'] = $id;
        }
        $errors = [];
        foreach ($values as $key => $value) {
            $field = $fields[$key] ?? null;
            if ($field === null || ! $field['editable']) {
                continue;
            }

            $valid = match ($field['type']) {
                'bool' => in_array($value, [0, 1, '0', '1', false, true], true),
                'enum' => in_array((string) $value, array_map('strval', $field['options']), true),
                'enma' => array_key_exists((string) $value, $field['options']),
                'num' => is_numeric($value) && $value >= -1,
                default => true,
            };
            if (! $valid) {
                $message = match ($field['type']) {
                    'bool' => 'must_be_boolean',
                    'num' => 'must_be_numeric',
                    default => 'invalid_value_given',
                };
                $errors[$key] = Config::lang_f($message, $key);
            }
            if ($field['type'] === 'pass') {
                $messages = validate_password((string) $value);
                if ($messages !== []) {
                    $errors[$key] = $messages[0];
                }
            }
        }
        if (($values['target_domain'] ?? null) === $id) {
            $errors['target_domain'] = Config::lang('alias_domain_to_itsself');
        }

        // A custom field definition can restrict the choices, but mutations
        // still require an authorized source and a valid, unchained target.
        if (DomainAliasFields::hasHook() && ($new || array_key_exists('target_domain', $values))) {
            [$sources, $targets] = $this->options($domains);
            if ($new && ! in_array($id, $sources, true)) {
                $errors['alias_domain'] ??= Config::lang_f('invalid_value_given', 'alias_domain');
            }
            if (! in_array($values['target_domain'] ?? null, $targets, true)) {
                $errors['target_domain'] ??= Config::lang_f('invalid_value_given', 'target_domain');
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, Field>  $fields
     * @param  array<string, scalar|null>  $values
     * @param  array<string, scalar|null>  $defaults
     * @return array<string, scalar|null>
     */
    private function fieldValues(array $fields, bool $new, array $values, array $defaults = []): array
    {
        $result = [];
        foreach ($fields as $key => $field) {
            if ($key === 'alias_domain' || $key === 'created' || $key === 'modified') {
                continue;
            }
            if ($field['editable'] && array_key_exists($key, $values)) {
                $result[$key] = $values[$key];
            } elseif ($new) {
                $result[$key] = $defaults[$key] ?? $field['default'];
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $domains
     * @return array{list<string>, array<string, string>}
     */
    public function delete(array $domains, string $id): array
    {
        $id = strtolower($id);
        $target = $this->connection()->transaction(function () use ($domains, $id): ?string {
            $alias = $this->scoped($domains)->where('alias_domain', $id);
            $target = (clone $alias)->lockForUpdate()->value('target_domain');
            if ($target !== null && DomainAliasFields::hasHook() && empty(($this->find($domains, $id) ?? [])['_can_delete'])) {
                return null;
            }

            return is_string($target) && $alias->delete() === 1 ? $target : null;
        }, 3);
        if ($target === null) {
            return [[], ['alias_domain' => Config::lang('alias_domain_does_not_exist')]];
        }

        db_log($id, 'delete_alias_domain', $target);

        return [[Config::lang_f('pDelete_delete_success', "$id -> $target")], []];
    }

    /** @param array<string, Field> $fields */
    private function customProjection(Builder $query, array $fields): Builder
    {
        $columns = ['alias_domain', 'target_domain', 'description', 'created', 'modified', 'active'];
        foreach ($fields as $key => $field) {
            if ($field['not_in_db'] || (! $field['display_in_list'] && ! $field['display_in_form'])) {
                continue;
            }

            // SQL fragments come from the installation's PHP callback.
            if ($field['extrafrom'] !== '') {
                $table = table_by_key('alias_domain');
                $from = $from ?? $table;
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
        if (! isset($fields['_can_edit'])) {
            $query->selectRaw('0 AS _can_edit');
        }
        if (! isset($fields['_can_delete'])) {
            $query->selectRaw('0 AS _can_delete');
        }
        if (isset($from)) {
            /** @var literal-string&non-falsy-string $from */
            $query->from(new Expression($from));
        }

        return $query->addSelect(array_values(array_unique($columns)));
    }

    /** @param list<string> $domains */
    private function scoped(array $domains): Builder
    {
        return $this->table('alias_domain')->whereIn('alias_domain', $domains);
    }

    private function table(string $key): Builder
    {
        $connection = $this->connection();

        // The configured PFA table name already includes mapping, prefix and engine quoting.
        /** @var literal-string $table */
        $table = table_by_key($key);

        return $connection->table(new Expression($table));
    }

    private function connection(): Connection
    {
        if ($this->connection === null) {
            $pdo = db_connect();
            $this->connection = match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
                'mysql' => new MySqlConnection($pdo),
                'pgsql' => new PostgresConnection($pdo),
                'sqlite' => new SQLiteConnection($pdo),
                default => throw new RuntimeException('Unsupported Postfix Admin database driver.'),
            };
        }

        return $this->connection;
    }
}
