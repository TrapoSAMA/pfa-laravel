<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Field definition derived from Postfix Admin model/PFAHandler.php. See licenses/postfixadmin.

final class AccountField
{
    /** @param array<array-key, mixed> $options
     * @return array<string, mixed>
     */
    public static function define(int $allow_editing, int $display_in_form, int $display_in_list, string $type, string $PALANG_label, string $PALANG_desc, $default = '', array $options = [], $not_in_db = 0, int $dont_write_to_db = 0, string $select = '', string $extrafrom = '', string $linkto = ''): array
    {
        if ($PALANG_label != '') {
            $PALANG_label = Config::lang($PALANG_label);
        }
        if ($PALANG_desc != '') {
            $PALANG_desc = Config::lang($PALANG_desc);
        }

        if (is_array($not_in_db)) { // remaining parameters provided in named array
            trigger_error('PFAHandler::pacol() - passing mutiopt as an array is deprecated, please use the remaining parameters', E_USER_DEPRECATED);
            $found = false;
            foreach ($not_in_db as $key => $value) {
                if ($key === 'not_in_db') {
                    $found = true;
                }
                $$key = $value; // extract everything to the matching variable
            }
            if (! $found) {
                $not_in_db = 0; //
            }
        }

        return [
            'editable' => $allow_editing,
            'display_in_form' => $display_in_form,
            'display_in_list' => $display_in_list,
            'type' => $type,
            'label' => $PALANG_label,   // $PALANG field label
            'desc' => $PALANG_desc,    // $PALANG field description
            'default' => $default,
            'options' => $options,
            'not_in_db' => $not_in_db,
            'dont_write_to_db' => $dont_write_to_db,
            'select' => $select,         // replaces the field name after SELECT
            'extrafrom' => $extrafrom,      // added after FROM xy - useful for JOINs etc.
            'linkto' => $linkto,         // make the value a link - %s will be replaced with the ID
        ];
    }
}
