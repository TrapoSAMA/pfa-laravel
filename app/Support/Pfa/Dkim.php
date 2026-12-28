<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Database\Query\Builder;

final class Dkim extends AutoNumberedAccount
{
    protected const TABLE = 'dkim';

    protected const MODULE = 'dkim';

    protected const FORM_CREATE_TITLE = 'pDkim_new_key';

    protected const FORM_EDIT_TITLE = 'pDkim_edit_key';

    protected const ALREADY_EXISTS = 'dkim_already_exists';

    protected const DOES_NOT_EXIST = 'dkim_does_not_exist';

    protected const CREATE_ACTION = 'create_dkim_entry';

    protected const DELETE_ACTION = 'delete_dkim_entry';

    protected const LABEL_FIELD = 'description';

    protected const COLUMNS = ['id', 'description', 'selector', 'domain_name'];

    protected const ORDER = ['domain_name', 'selector'];

    protected const SECRET_FIELDS = ['private_key'];

    protected function recordFields(): array
    {
        [$private, $public] = $this->new && $this->domains !== [] ? self::generateKeyPair() : ['', ''];

        return [
            'id' => AccountField::define(0, 0, 1, 'num', 'pFetchmail_field_id', '', dont_write_to_db: 1),
            'description' => AccountField::define(1, 1, 1, 'text', 'description', ''),
            'selector' => AccountField::define(1, 1, 1, 'text', 'pDkim_field_selector', 'pDkim_field_selector_desc'),
            'domain_name' => AccountField::define(1, 1, 1, 'enum', 'domain', 'pDkim_field_domain_desc', options: $this->domains),
            'private_key' => AccountField::define(1, 1, 0, 'txta', 'pDkim_field_pkey', 'pDkim_field_pkey_desc', $private),
            'public_key' => AccountField::define(1, 1, 0, 'txta', 'pDkim_field_pub', 'pDkim_field_pub_desc', $public),
        ];
    }

    /** @return array{string, string} */
    private static function generateKeyPair(): array
    {
        if (! function_exists('openssl_pkey_new')) {
            return ['', ''];
        }

        $key = openssl_pkey_new(['digest_alg' => 'sha512', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || ! openssl_pkey_export($key, $private)) {
            return ['', ''];
        }

        $details = openssl_pkey_get_details($key);

        return $details === false ? ['', ''] : [trim($private), trim($details['key'])];
    }

    /** @return array<int, string> */
    public function signingOptions(): array
    {
        $options = [];
        foreach ($this->projection(false)->orderBy('domain_name')->orderBy('selector')->get() as $row) {
            $options[(int) $row->id] = "$row->domain_name:$row->selector ($row->description) [$row->id]";
        }

        return $options;
    }

    protected function scope(): Builder
    {
        return $this->database->table('dkim')->whereIn('domain_name', $this->domains);
    }

    protected function validateOperation(#[\SensitiveParameter] array &$values, array &$errors): void
    {
        if (($this->new || array_key_exists('domain_name', $values))
            && ! in_array($values['domain_name'] ?? null, $this->domains, true)) {
            $errors['domain_name'] = Config::lang_f('invalid_value_given', 'domain_name');
        }
    }

    protected function afterDelete(int|string $id): void
    {
        // SQLite installations can have foreign-key enforcement disabled.
        if (db_sqlite()) {
            $this->database->table('dkim_signing')->where('dkim_id', $id)->delete();
        }
    }

    protected function deleteAudit(#[\SensitiveParameter] array $row): array
    {
        $domain = $row['domain_name'];
        $description = $row['description'] ?? '';

        return [is_string($domain) ? $domain : '', is_string($description) ? $description : ''];
    }
}
