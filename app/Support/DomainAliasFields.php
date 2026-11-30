<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\Config;
use App\Support\Pfa\AccountField;

/**
 * @phpstan-type Field array{editable: int, display_in_form: int, display_in_list: int, type: string, label: string, desc: string, default: scalar|null, options: array<array-key, scalar>, not_in_db: int, dont_write_to_db: int, select: string, extrafrom: string, linkto: string}
 */
final class DomainAliasFields
{
    /**
     * @param  list<string>  $sources
     * @param  list<string>  $targets
     * @return array<string, Field>
     */
    public static function make(bool $new = false, array $sources = [], array $targets = []): array
    {
        $fields = [
            'alias_domain' => AccountField::define((int) $new, 1, 1, 'enum', 'pCreate_alias_domain_alias', 'pCreate_alias_domain_alias_text', options: array_combine($sources, $sources), linkto: 'list-virtual.php?domain=%s'),
            'target_domain' => AccountField::define(1, 1, 1, 'enum', 'pCreate_alias_domain_target', 'pCreate_alias_domain_target_text', options: array_combine($targets, $targets)),
            'description' => AccountField::define(1, 1, 1, 'text', 'description', ''),
            'created' => AccountField::define(0, 0, 0, 'ts', 'created', ''),
            'modified' => AccountField::define(0, 0, 1, 'ts', 'last_modified', ''),
            'active' => AccountField::define(1, 1, 1, 'bool', 'active', '', 1),
            '_can_edit' => AccountField::define(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '1 as _can_edit'),
            '_can_delete' => AccountField::define(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '1 as _can_delete'),
        ];

        $hook = Config::read('alias_domain_struct_hook');

        /** @var array<string, Field> $fields */
        $fields = is_callable($hook) ? $hook($fields) : $fields;

        return $fields;
    }

    public static function hasHook(): bool
    {
        return is_callable(Config::read('alias_domain_struct_hook'));
    }
}
