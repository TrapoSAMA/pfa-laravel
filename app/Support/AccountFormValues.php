<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class AccountFormValues
{
    /**
     * @param  array<string, array{editable: int|bool, display_in_form: int|bool, type: string}>  $fields
     * @return ($expandLists is false ? array<string, string> : array<string, string|list<string>>)
     *
     * @throws InvalidArgumentException If the submitted values have an unexpected shape.
     */
    public static function from(mixed $input, array $fields, bool $expandLists = true): array
    {
        if (! is_array($input)) {
            throw new InvalidArgumentException('Expected an array of account form values.');
        }

        $values = [];
        foreach ($fields as $key => $field) {
            if (! $field['editable'] || ! $field['display_in_form'] || ! array_key_exists($key, $input)) {
                continue;
            }

            $value = $input[$key] ?? '';
            if ($expandLists && $field['type'] === 'list') {
                $values[$key] = is_array($value)
                    ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== ''))
                    : [];

                continue;
            }
            if (! is_scalar($value)) {
                throw new InvalidArgumentException('Expected a scalar account form value.');
            }

            $values[$key] = $expandLists && $field['type'] === 'txtl'
                ? (preg_split('/[\r\n,]+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [])
                : (string) $value;
        }

        return $values;
    }
}
