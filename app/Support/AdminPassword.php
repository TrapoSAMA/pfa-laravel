<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\AccountField;
use App\Support\Pfa\Config;
use App\Support\Pfa\Login;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use SensitiveParameter;

/**
 * The caller supplies the authenticated administrator. The active account and
 * its current password are verified before replacing the stored hash.
 *
 * @phpstan-import-type Field from DomainAliasFields
 */
final readonly class AdminPassword
{
    public function __construct(private PostfixAdminDatabase $database) {}

    /** @return array<string, Field> */
    public function fields(): array
    {
        $fields = [
            'username' => AccountField::define(0, 1, 1, 'text', 'admin', ''),
            'oldpass' => AccountField::define(1, 1, 0, 'pass', 'pPassword_password_current', '', not_in_db: 1),
            'password' => AccountField::define(1, 1, 0, 'pass', 'pPassword_password', ''),
            'password2' => AccountField::define(1, 1, 0, 'pass', 'pPassword_password2', '', dont_write_to_db: 1, select: 'password as password2'),
            '_can_delete' => AccountField::define(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '0 as _can_delete'),
            '_can_edit' => AccountField::define(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '1 as _can_edit'),
        ];
        $hook = Config::read('admin_struct_hook');

        /** @var array<string, Field> $fields */
        $fields = is_callable($hook) ? $hook($fields) : $fields;
        foreach ($fields as $key => &$field) {
            if (! in_array($key, ['oldpass', 'password', 'password2'], true)) {
                $field['editable'] = 0;
            }
        }

        return $fields;
    }

    /** @return array<string, mixed>|null */
    public function find(string $actor): ?array
    {
        $fields = array_diff_key($this->fields(), array_flip(['oldpass', 'password', 'password2']));
        $row = $this->database->projectFields('admin', ['username'], $this->account($actor), $fields)->first();

        return $row === null ? null : (array) $row;
    }

    /** @return array<string, string> Field errors, or an empty array on success. */
    public function change(
        string $actor,
        #[SensitiveParameter] string $current,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $confirmation,
    ): array {
        $errors = [];
        if ($password === '') {
            $errors['password'] = Config::lang('pPassword_password_text_error');
        } else {
            $policy = validate_password($password);
            if ($policy !== []) {
                $errors['password'] = $policy[0];
            }
        }
        if ($password !== $confirmation) {
            $errors['password2'] = Config::lang('pEdit_mailbox_password_text_error');
        }

        try {
            $errors = $this->database->connection()->transaction(function () use ($actor, $current, $password, $errors): array {
                $query = $this->account($actor);
                $stored = (clone $query)->lockForUpdate()->value('password');
                $field = $this->fields()['password'] ?? null;
                if (! is_string($stored) || empty($this->find($actor)['_can_edit'])
                    || empty($field['editable']) || $field['not_in_db'] || $field['dont_write_to_db']) {
                    return ['username' => Config::lang('admin_does_not_exist')];
                }
                if (! (new Login('admin'))->login($actor, $current)) {
                    $errors = ['oldpass' => Config::lang('pPassword_password_current_text_error')] + $errors;
                }
                if ($errors !== []) {
                    return $errors;
                }

                $hash = pacrypt($password, '', $actor);
                $changed = $query->where('password', $stored)->update([
                    'password' => $hash,
                    'modified' => $this->database->connection()->raw('CURRENT_TIMESTAMP'),
                ]);

                if ($changed !== 1 && ! hash_equals($stored, $hash)) {
                    return ['oldpass' => Config::lang('pPassword_password_current_text_error')];
                }
                Pfa\AdminTokens::passwordChanged($this->database, $actor);

                return [];
            }, 3);
        } catch (QueryException $error) {
            error_log('Administrator password update failed. SQLSTATE: '.$error->getCode());

            return ['username' => Config::lang_f('pPassword_result_error', $actor)];
        }

        if ($errors === []) {
            db_log('', 'edit_password', $actor, $actor);
        }

        return $errors;
    }

    private function account(string $actor): Builder
    {
        return $this->database->table('admin')->where('username', $actor)->where('active', true);
    }
}
