<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\Config;

/**
 * Adapter for the shared PostfixAdmin CLI tasks. Storage and validation use the
 * same service as the web routes.
 *
 * @phpstan-import-type Field from DomainAliasFields
 */
final class DomainAliasCli
{
    public const TASKS = ['Help', 'Add', 'Update', 'Delete', 'View', 'Scheme'];

    /** @var list<string> */
    public array $taskNames = self::TASKS;

    /** @var array<array-key, string> */
    public array $errormsg = [];

    /** @var array<array-key, string> */
    public array $infomsg = [];

    private readonly DomainAliases $aliases;

    /** @var list<string> */
    private readonly array $domains;

    private string $id = '';

    /** @var array<string, string|int> */
    private array $values = [];

    /** @var array<string, mixed> */
    private array $row = [];

    public function __construct(private readonly int $new = 0)
    {
        $this->aliases = app(DomainAliases::class);
        /** @var list<string> $domains */
        $domains = list_domains();
        $this->domains = $domains;
    }

    public function getId_field(): string
    {
        return 'alias_domain';
    }

    public function init(string $id): bool
    {
        $this->id = strtolower($id);
        $exists = $this->aliases->find($this->domains, $id) !== null;
        if ($exists === (bool) $this->new) {
            $this->errormsg['alias_domain'] = Config::lang($exists ? 'alias_domain_already_exists' : 'alias_domain_does_not_exist');

            return false;
        }

        if ($this->new && empty($this->getStruct()['alias_domain']['options'])) {
            $this->errormsg[] = Config::lang('pCreate_alias_domain_error4');

            return false;
        }

        return true;
    }

    /** @param array<string, string|int> $values */
    public function set(array $values): bool
    {
        unset($values['alias_domain']);
        $this->values = $values;
        $this->errormsg = $this->aliases->validationErrors($this->domains, $this->id, (bool) $this->new, $this->values);

        return $this->errormsg === [];
    }

    public function save(): bool
    {
        [$this->infomsg, $this->errormsg] = $this->aliases->save(
            $this->domains,
            $this->new ? null : $this->id,
            $this->values + ['alias_domain' => $this->id],
        );

        return $this->errormsg === [];
    }

    public function delete(): bool
    {
        [$this->infomsg, $this->errormsg] = $this->aliases->delete($this->domains, $this->id);

        return $this->errormsg === [];
    }

    public function view(): bool
    {
        $query = $this->aliases->filteredList($this->domains, ['alias_domain' => $this->id], []);
        $this->row = $this->aliases->listRows($query, $this->getStruct())[$this->id] ?? [];
        if ($this->row === []) {
            $this->errormsg['alias_domain'] = Config::lang('alias_domain_does_not_exist');
        }

        return $this->row !== [];
    }

    /** @return array<string, mixed> */
    public function result(): array
    {
        return $this->row;
    }

    /** @return array<string, Field> */
    public function getStruct(): array
    {
        $fields = $this->aliases->fields($this->domains, (bool) $this->new);
        foreach ($fields as &$field) {
            if ($field['type'] === 'enum') {
                $field['options'] = array_values($field['options']);
            }
        }
        unset($field);

        return $fields;
    }
}
