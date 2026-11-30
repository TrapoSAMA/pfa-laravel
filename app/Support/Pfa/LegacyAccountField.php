<?php

declare(strict_types=1);

namespace App\Support\Pfa;

/** Transitional adapter for field hooks written against the retired API. */
final class LegacyAccountField
{
    public static function pacol(int $allow_editing, int $display_in_form, int $display_in_list, string $type, string $PALANG_label, string $PALANG_desc, $default = '', array $options = [], $not_in_db = 0, int $dont_write_to_db = 0, string $select = '', string $extrafrom = '', string $linkto = ''): array
    {
        return AccountField::define($allow_editing, $display_in_form, $display_in_list, $type, $PALANG_label,
            $PALANG_desc, $default, $options, $not_in_db, $dont_write_to_db, $select, $extrafrom, $linkto);
    }
}
