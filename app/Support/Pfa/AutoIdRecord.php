<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\PostfixAdminDatabase;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Auto-increment record operations shared by the web and console entry points.
 * Web callers authenticate the actor and enforce required_role. An empty actor
 * is reserved for trusted local console commands.
 */
abstract class AutoIdRecord
{
    protected const TABLE = '';

    protected const MODULE = '';

    protected const FORM_CREATE_TITLE = '';

    protected const FORM_EDIT_TITLE = '';

    protected const ALREADY_EXISTS = '';

    protected const DOES_NOT_EXIST = '';

    protected const CREATE_ACTION = '';

    protected const EDIT_ACTION = 'edit_dkim_entry';

    protected const DELETE_ACTION = '';

    protected const GLOBAL_ROLE_SETTING = 'dkim_all_admins';

    protected const PREFILL = [];

    protected const LABEL_FIELD = '';

    protected const COLUMNS = [];

    protected const ORDER = [];

    protected const SECRET_FIELDS = [];

    protected const WRITE_ONLY_FIELDS = [];

    /** @var list<string> */
    public array $taskNames = ['Help', 'Add', 'Update', 'Delete', 'View', 'Scheme'];

    /** @var array<array-key, string> */
    public array $errormsg = [];

    /** @var array<array-key, string> */
    public array $infomsg = [];

    /** @var list<string> */
    protected array $domains;

    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<array-key, mixed> */
    private array $result = [];

    private ?int $id = null;

    private bool $validated = false;

    /** @var array<string, array<string, mixed>> */
    private array $fields;

    public function __construct(
        protected readonly int $new = 0,
        protected readonly string $actor = '',
        int $isAdmin = 1,
        protected readonly PostfixAdminDatabase $database = new PostfixAdminDatabase,
    ) {
        /** @var list<string> $domains */
        $domains = $actor === '' ? list_domains() : list_domains_for_admin($actor);
        $this->domains = $isAdmin ? $domains : [];
        $this->fields = $this->recordFields() + [
            '_can_edit' => PFAHandler::pacol(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '1 as _can_edit'),
            '_can_delete' => PFAHandler::pacol(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '1 as _can_delete'),
        ];

        $hook = Config::read(static::TABLE.'_struct_hook');
        if (is_callable($hook)) {
            $this->fields = $hook($this->fields);
        }
        foreach (static::SECRET_FIELDS as $field) {
            if (isset($this->fields[$field])) {
                $this->fields[$field]['display_in_list'] = 0;
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    abstract protected function recordFields(): array;

    abstract protected function scope(): Builder;

    /**
     * @param  array<string, mixed>  $row
     * @return array{string, string}
     */
    abstract protected function deleteAudit(array $row): array;

    /** @param array<string, mixed> $values */
    abstract protected function validateScope(array &$values): void;

    protected function afterDelete(int $id): void {}

    /** @param array<string, mixed> $values */
    protected function saveAuditDomain(array $values): string
    {
        return '';
    }

    /** @param array<string, mixed> $row */
    protected function deletionLabel(array $row): string
    {
        return $this->label();
    }

    /** @return array<string, scalar|list<string>> */
    public function webformConfig(): array
    {
        return [
            'formtitle_create' => static::FORM_CREATE_TITLE,
            'formtitle_edit' => static::FORM_EDIT_TITLE,
            'create_button' => 'pFetchmail_new_entry',
            'required_role' => static::GLOBAL_ROLE_SETTING === null || Config::bool(static::GLOBAL_ROLE_SETTING) ? 'admin' : 'global-admin',
            'listview' => 'list.php?table='.static::MODULE,
            'early_init' => 0,
            'prefill' => static::PREFILL,
        ];
    }

    /** @return array<string, scalar> */
    public function getMsg(): array
    {
        return ['id_field' => 'id', 'can_create' => true, 'show_simple_search' => false];
    }

    /** @return array<string, array<string, mixed>> */
    public function getStruct(): array
    {
        return $this->fields;
    }

    public function prefill(string $field, string $value): void
    {
        if (isset($this->fields[$field])) {
            $this->fields[$field]['default'] = $value;
        }
    }

    public function getId_field(): string
    {
        return 'id';
    }

    /** @return array<array-key, mixed> */
    public function result(): array
    {
        return $this->result;
    }

    public function init(string $id): bool
    {
        $this->validated = false;
        $this->errormsg = $this->infomsg = $this->result = [];
        $this->id = null;
        if ($this->new && $id === '') {
            return true;
        }

        $numericId = ctype_digit($id) ? filter_var(ltrim($id, '0'), FILTER_VALIDATE_INT) : false;
        $this->id = is_int($numericId) && $numericId > 0 ? $numericId : null;
        if ($this->new) {
            $this->errormsg['id'] = $this->id !== null && $this->scope()->where('id', $this->id)->exists()
                ? Config::lang(static::ALREADY_EXISTS)
                : 'auto_increment value, you must pass an empty string!';

            return false;
        }
        if ($this->view()) {
            return true;
        }

        $this->errormsg['id'] = Config::lang(static::DOES_NOT_EXIST);

        return false;
    }

    public function view(): bool
    {
        if ($this->id === null) {
            $this->result = [];

            return false;
        }

        $query = $this->database->connection()->query()
            ->fromSub($this->projection(true)->where('id', $this->id), 'account_record');
        $dates = $this->selectDisplayDates($query);
        $record = $query->first();
        $this->result = $record === null ? [] : $this->displayRow((array) $record, $dates);

        return $record !== null;
    }

    /** @param array<string, mixed> $values */
    public function set(array $values): bool
    {
        $this->validated = false;
        $this->values = [];
        if (! $this->new && empty($this->result['_can_edit'])) {
            $this->errormsg[] = Config::lang_f('edit_not_allowed', $this->label());

            return false;
        }

        foreach ($this->fields as $key => $field) {
            if ($key === 'id' || str_starts_with($key, '_can_')) {
                continue;
            }
            if (! $this->new && (empty($field['editable']) || ! isset($values[$key]))) {
                continue;
            }

            $value = ! empty($field['editable']) ? ($values[$key] ?? $field['default']) : $field['default'];
            if (! $this->new && $value === '' && in_array($field['type'], ['pass', 'b64p'], true)) {
                continue;
            }
            $options = $field['options'];
            if (! is_scalar($value) && $value !== null) {
                $this->errormsg[$key] = Config::lang_f('invalid_value_given', $key);

                continue;
            }
            $valid = match ($field['type']) {
                'enum' => is_array($options) && in_array($value, $options),
                'enma' => is_array($options) && array_key_exists((string) $value, $options),
                'num' => is_numeric($value) && $value >= -1,
                'bool' => in_array($value, [0, 1, '0', '1', true, false], true),
                default => true,
            };
            if (! $valid) {
                $message = match ($field['type']) {
                    'bool' => 'must_be_boolean',
                    'num' => 'must_be_numeric',
                    default => 'invalid_value_given',
                };
                $this->errormsg[$key] = Config::lang_f($message, $key);

                continue;
            }
            if ($field['type'] === 'pass') {
                $errors = validate_password((string) $value);
                if ($errors !== []) {
                    $this->errormsg[$key] = $errors[0];

                    continue;
                }
            }
            if ($field['not_in_db'] || $field['dont_write_to_db'] || in_array($field['type'], ['quot', 'vnum', 'vtxt'], true)) {
                continue;
            }

            $this->values[$key] = match ($field['type']) {
                'bool' => (int) $value,
                'b64p' => base64_encode((string) $value),
                'pass' => pacrypt((string) $value),
                default => $value,
            };
        }
        $this->validateScope($this->values);

        return $this->validated = $this->errormsg === [];
    }

    public function save(): bool
    {
        if (! $this->validated) {
            return false;
        }

        $connection = $this->database->connection();
        $timestamp = $connection->raw('CURRENT_TIMESTAMP');
        try {
            $saved = $connection->transaction(function () use ($timestamp): bool {
                if ($this->new) {
                    return $this->database->table(static::TABLE)->insert(array_replace($this->values, ['created' => $timestamp, 'modified' => $timestamp]));
                }

                if ($this->id === null || ! $this->lockKey() || ! $this->view() || empty($this->result['_can_edit'])) {
                    return false;
                }

                $this->scope()->where('id', $this->id)->update(array_replace($this->values, ['modified' => $timestamp]));

                return true;
            }, 3);
        } catch (QueryException $error) {
            self::logDatabaseError($error);
            $saved = false;
        }
        $this->validated = false;
        if (! $saved) {
            $this->errormsg[] = Config::lang('pFetchmail_database_save_error');

            return false;
        }

        db_log($this->saveAuditDomain($this->values), $this->new ? static::CREATE_ACTION : static::EDIT_ACTION, $this->new ? '' : (string) $this->id, $this->auditActor());
        $this->infomsg['success'] = Config::lang('pFetchmail_database_save_success');

        return true;
    }

    public function delete(): bool
    {
        if ($this->id === null) {
            return false;
        }

        try {
            $deleted = $this->database->connection()->transaction(function (): ?array {
                if ($this->id === null || ! $this->lockKey() || ! $this->view() || empty($this->result['_can_delete'])) {
                    return null;
                }

                if ($this->scope()->where('id', $this->id)->delete() !== 1) {
                    return null;
                }
                $this->afterDelete($this->id);

                return $this->result;
            }, 3);
        } catch (QueryException $error) {
            self::logDatabaseError($error);
            $this->errormsg[] = Config::lang('pFetchmail_database_save_error');

            return false;
        }
        if ($deleted === null) {
            $this->errormsg[] = Config::lang(static::DOES_NOT_EXIST);

            return false;
        }

        [$domain, $data] = $this->deleteAudit($deleted);
        db_log($domain, static::DELETE_ACTION, $data, $this->auditActor());
        $this->infomsg[] = Config::lang_f('pDelete_delete_success', $this->deletionLabel($deleted));

        return true;
    }

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     */
    public function getList(array $search, array $modes = [], int $limit = -1, int $offset = -1): bool
    {
        $query = $this->filtered($search, $modes);
        if ($limit >= 0 && $offset >= 0) {
            $query->limit($limit)->offset($offset);
        }
        $this->result = [];
        $dates = $this->selectDisplayDates($query);
        foreach ($query->get() as $row) {
            $this->result[$row->id] = $this->displayRow((array) $row, $dates);
        }

        return true;
    }

    /** @return list<string> */
    private function selectDisplayDates(Builder $query): array
    {
        $dates = [];
        $query->select('*');
        foreach ($this->fields as $key => $field) {
            if ($field['type'] !== 'ts' || $field['not_in_db'] || ! $field['display_in_list']) {
                continue;
            }
            $dates[] = $key;
            $column = $query->getGrammar()->wrap($key);
            $alias = $query->getGrammar()->wrap('_display_'.$key);
            $expression = match (true) {
                db_pgsql() => "TO_CHAR($column, ?)",
                db_sqlite() => "strftime(?, $column)",
                default => "DATE_FORMAT($column, ?)",
            };
            $format = Config::lang(db_pgsql() ? 'dateformat_pgsql' : 'dateformat_mysql');
            /** @var literal-string $sql */
            $sql = "$expression AS $alias";
            $query->selectRaw($sql, [$format]);
        }

        return $dates;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $dates
     * @return array<string, mixed>
     */
    private function displayRow(array $row, array $dates): array
    {
        foreach ($this->fields as $key => $field) {
            if ($field['type'] === 'bool' && isset($row[$key])) {
                $row[$key] = (int) in_array($row[$key], [true, 1, '1', 't'], true);
                $row['_'.$key] = Config::lang($row[$key] ? 'YES' : 'NO');
            }
        }
        foreach ($dates as $key) {
            $row['_'.$key] = $row[$key];
            $row[$key] = $row['_display_'.$key];
            unset($row['_display_'.$key]);
        }

        return $row + ['_can_edit' => 0, '_can_delete' => 0];
    }

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     * @return list<string>
     */
    public function getPagebrowser(array $search, array $modes): array
    {
        $query = $this->filtered($search, $modes)->reorder();
        $sql = $query->toSql();

        $order = implode(', ', static::ORDER);
        /** @var list<string> $pages */
        $pages = create_page_browser(static::LABEL_FIELD, "FROM ($sql) AS account_records ORDER BY $order", $query->getBindings());

        return $pages;
    }

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     */
    private function filtered(array $search, array $modes): Builder
    {
        $query = $this->database->connection()->query()->fromSub($this->projection(false), 'account_records');
        foreach (static::ORDER as $column) {
            $query->orderBy($column);
        }
        foreach (array_intersect_key($search, $this->fields) as $field => $value) {
            $definition = $this->fields[$field];
            if (in_array($field, static::SECRET_FIELDS, true) || (! $definition['display_in_list'] && ! $definition['display_in_form'])
                || $definition['not_in_db'] || $definition['type'] === 'pass') {
                continue;
            }

            $mode = $modes[$field] ?? '=';
            match ($mode) {
                'NULL' => $query->whereNull($field),
                'NOTNULL' => $query->whereNotNull($field),
                'CONT' => $query->where($field, 'like', '%'.$value.'%'),
                'LIKE', '=', '!=', '<>', '<', '<=', '>', '>=' => $query->where($field, $mode, $definition['type'] === 'bool' ? (bool) $value : $value),
                default => throw new InvalidArgumentException('Unsupported account search mode.'),
            };
        }

        return $query;
    }

    protected function projection(bool $includeForm): Builder
    {
        $fields = array_diff_key($this->fields, array_flip(static::WRITE_ONLY_FIELDS));
        if (! $includeForm) {
            $fields = array_diff_key($fields, array_flip(static::SECRET_FIELDS));
            $fields = array_filter($fields, static fn (array $field): bool => $field['type'] !== 'pass');
        }
        foreach (static::ORDER as $column) {
            if (isset($fields[$column])) {
                $fields[$column]['display_in_list'] = 1;
            }
        }

        /** @var array<string, array{not_in_db: int, display_in_list: int, display_in_form: int, extrafrom: string, select: string}> $fields */
        return $this->database->projectFields(static::TABLE, static::COLUMNS, $this->scope(), $fields);
    }

    private function lockKey(): bool
    {
        return $this->scope()->where('id', $this->id)->lockForUpdate()->first(['id']) !== null;
    }

    private function label(): string
    {
        return is_string($this->result[static::LABEL_FIELD] ?? null) ? $this->result[static::LABEL_FIELD] : (string) $this->id;
    }

    private function auditActor(): ?string
    {
        return $this->actor === '' ? null : $this->actor;
    }

    private static function logDatabaseError(QueryException $error): void
    {
        // QueryException includes SQL bindings, which can contain credentials.
        error_log(static::MODULE.' database operation failed. SQLSTATE: '.$error->getCode());
    }
}
