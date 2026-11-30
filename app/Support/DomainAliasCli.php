<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\AccountWrite;
use App\Support\Pfa\Config;

/**
 * Adapter for the shared PostfixAdmin CLI tasks. Storage and validation use the
 * same service as the web routes.
 *
 * @phpstan-import-type Field from DomainAliasFields
 */
final class DomainAliasCli implements AccountWrite
{
    public const TASKS = ['Help', 'Add', 'Update', 'Delete', 'View', 'Scheme'];

    /** @var list<string> */
    public array $taskNames = self::TASKS;

    private readonly DomainAliases $aliases;

    /** @var list<string> */
    private readonly array $domains;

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

    /** @return array<array-key, string> */
    public function writeTargetErrors(string $id): array
    {
        $exists = $this->aliases->find($this->domains, $id) !== null;
        if ($exists === (bool) $this->new) {
            return ['alias_domain' => $exists ? Config::lang('alias_domain_already_exists') : $this->notFoundMessage()];
        }

        return $this->new && empty($this->getStruct()['alias_domain']['options'])
            ? [Config::lang('pCreate_alias_domain_error4')] : [];
    }

    /** @param array<string, mixed> $values
     * @return array<array-key, string>
     */
    public function writeInputErrors(string $id, array $values): array
    {
        [$values, $errors] = $this->normalize($values);

        return $errors === [] ? $this->aliases->validationErrors($this->domains, strtolower($id), (bool) $this->new, $values) : $errors;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{array<string, string|int>, array<string, string>}
     */
    private function normalize(array $values): array
    {
        unset($values['alias_domain']);
        $input = $errors = [];
        foreach ($values as $field => $value) {
            if (is_string($value) || is_int($value) || is_bool($value)) {
                $input[$field] = is_bool($value) ? (int) $value : $value;
            } else {
                $errors[$field] = Config::lang_f('invalid_value_given', $field);
            }
        }

        return [$input, $errors];
    }

    public function create(string $name, array $input): array
    {
        return $this->write($name, $input, true);
    }

    public function update(string $name, array $input): array
    {
        return $this->write($name, $input, false);
    }

    /** @param array<string, mixed> $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>}
     */
    private function write(string $id, array $input, bool $creating): array
    {
        if ($creating !== (bool) $this->new) {
            return ['saved' => false, 'errors' => [Config::lang_f('edit_not_allowed', $id)], 'messages' => []];
        }
        $errors = $this->writeTargetErrors($id);
        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'messages' => []];
        }
        [$input, $errors] = $this->normalize($input);
        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'messages' => []];
        }
        [$messages, $errors] = $this->aliases->save(
            $this->domains, $creating ? null : $id, $input + ['alias_domain' => $id],
        );

        return ['saved' => $errors === [], 'errors' => $errors, 'messages' => $messages];
    }

    public function remove(string $name): array
    {
        [$messages, $errors] = $this->aliases->delete($this->domains, $name);

        return ['saved' => $errors === [], 'errors' => $errors, 'messages' => $messages];
    }

    public function notFoundMessage(): string
    {
        return Config::lang('alias_domain_does_not_exist');
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $id = strtolower($id);
        $query = $this->aliases->filteredList($this->domains, ['alias_domain' => $id], []);

        return $this->aliases->listRows($query, $this->getStruct())[$id] ?? null;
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
