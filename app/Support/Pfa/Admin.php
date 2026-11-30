<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Form definitions derived from Postfix Admin model/AdminHandler.php. See licenses/postfixadmin.

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use SensitiveParameter;

final class Admin extends AccountRecord implements AccountRead, AccountWrite
{
    protected const TABLE = 'admin';

    protected const MODULE = 'admin';

    protected const ID_FIELD = 'username';

    protected const LABEL_FIELD = 'username';

    protected const ORDER = ['username'];

    protected const COLUMNS = ['username', 'superadmin', 'active'];

    protected const WRITE_ONLY_FIELDS = ['password', 'password2', 'token', 'token_validity', 'totp_secret'];

    protected const SECRET_FIELDS = self::WRITE_ONLY_FIELDS;

    protected const PREVALIDATED_FIELDS = ['domains', 'password2'];

    protected const FORM_CREATE_TITLE = 'pAdminCreate_admin_welcome';

    protected const FORM_EDIT_TITLE = 'pAdminEdit_admin_welcome';

    protected const CREATE_BUTTON = 'pAdminCreate_admin_button';

    protected const ALREADY_EXISTS = 'admin_already_exists';

    protected const DOES_NOT_EXIST = 'admin_does_not_exist';

    protected const CREATE_ACTION = 'create_admin';

    protected const EDIT_ACTION = 'edit_admin';

    protected const DELETE_ACTION = 'delete_admin';

    public array $taskNames = ['Help', 'Add', 'Update', 'Delete', 'View', 'Scheme', 'Resetmfa'];

    /** @var list<string>|null */
    private ?array $assignments = null;

    protected function recordFields(): array
    {
        if (db_pgsql()) {
            $domains_grouped = "array_to_string(array_agg(domain), ',')";
        } else { // mysql
            $domains_grouped = 'group_concat(domain)';
        }

        $passwordReset = (int) Config::bool('forgotten_admin_password_reset');

        $reset_by_sms = 0;
        if ($passwordReset && Config::read('sms_send_function')) {
            $reset_by_sms = 1;
        }

        $fields = [
            'username' => AccountField::define($this->new, 1, 1, 'text', 'admin', 'email_address', '', [], 0, 0, '', '', 'list.php?table=domain&username=%s'),
            'password' => AccountField::define(1, 1, 0, 'pass', 'password', ''),
            'password2' => AccountField::define(1, 1, 0, 'pass', 'password_again', '', '', [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ 'password as password2'
            ),

            'superadmin' => AccountField::define(1, 1, 0, 'bool', 'super_admin', 'super_admin_desc', 0
            ),

            'domains' => AccountField::define(1, 1, 0, 'list', 'domain', '', [], list_domains(),
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ "coalesce(domains,'') as domains"
                /* extrafrom set in domain_count */
            ),

            'domain_count' => AccountField::define(0, 0, 1, 'vnum', 'pAdminList_admin_count', '', '', [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ 'coalesce(__domain_count,0) as domain_count',
                /* extrafrom */ 'LEFT JOIN ( '.
                                 ' SELECT count(*) AS __domain_count, '.$domains_grouped.' AS domains, username AS __domain_username '.
                                 ' FROM '.table_by_key('domain_admins').
                                 " WHERE domain != 'ALL' GROUP BY username ".
                              ' ) AS __domain on username = __domain_username'),

            'active' => AccountField::define(1, 1, 1, 'bool', 'active', '', 1),
            'mfa' => AccountField::define(0, 0, 1, 'vnum', 'mfa', '', 0, [], 0, 1,
                "CASE WHEN totp_secret IS NOT NULL AND totp_secret <> '' THEN 1 ELSE 0 END AS mfa"),
            'phone' => AccountField::define(1, $reset_by_sms, 0, 'text', 'pCreate_mailbox_phone', 'pCreate_mailbox_phone_desc', ''),
            'email_other' => AccountField::define(1, $passwordReset, 0, 'mail', 'pCreate_mailbox_email', 'pCreate_mailbox_email_desc', ''),
            'token' => AccountField::define(0, 0, 0, 'text', '', ''),
            'token_validity' => AccountField::define(0, 0, 0, 'ts', '', '', date('Y-m-d H:i:s', time())),
            'created' => AccountField::define(0, 0, 0, 'ts', 'created', ''),
            'modified' => AccountField::define(0, 0, 1, 'ts', 'last_modified', ''),
        ];
        if (Config::bool('totp') && ! $this->new) {
            $fields['totp_action'] = AccountField::define(
                0, 1, 0, 'totp', 'pUsersMenu_totp', '', false,
                [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ "CASE WHEN active = '".db_get_boolean(true)."' AND totp_secret IS NOT NULL ".
                    "AND LENGTH(totp_secret) > 0 AND NOT (LENGTH(totp_secret) = 1 AND totp_secret = '0') ".
                    'THEN 1 ELSE 0 END AS totp_action'
            );
        }

        return $fields;
    }

    public function webformConfig(): array
    {
        return array_replace(parent::webformConfig(), ['required_role' => 'global-admin']);
    }

    protected function initialId(string $id): string
    {
        return $id;
    }

    protected function validNewId(): bool
    {
        if ($this->scope()->where('username', $this->id)->exists()) {
            $this->errormsg['username'] = Config::lang(self::ALREADY_EXISTS);

            return false;
        }
        $error = check_email((string) $this->id);
        if ($error !== '') {
            $this->errormsg[] = $error;
            $this->errormsg['username'] = Config::lang('pAdminCreate_admin_username_text_error1');
        }

        return $error === '';
    }

    protected function authorized(): bool
    {
        // An empty actor is reserved for the local CLI. Setup has already verified its setup password.
        return $this->administratorPortal && ($this->actor === ''
            || ($this->actor === 'setup.php' && defined('POSTFIXADMIN_SETUP') && $this->new)
            || $this->database->table('admin')->where('username', $this->actor)->where('active', true)->where('superadmin', true)->exists());
    }

    protected function scope(): Builder
    {
        $query = $this->database->table('admin');

        return $this->authorized() ? $query : $query->whereRaw('1 = 0');
    }

    protected function prepareInput(array $input): void
    {
        $this->assignments = $this->validateInput($input, $this->errormsg);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<array-key, string>  $errors
     *
     * @param-out array<array-key, string> $errors
     *
     * @return list<string>|null
     */
    private function validateInput(array $input, array &$errors): ?array
    {
        $assignments = null;
        $definition = $this->getStruct()['domains'] ?? [];
        if (! empty($definition['editable']) && ($this->new || isset($input['domains']))) {
            $domains = $input['domains'] ?? $definition['default'];
            $domains = is_string($domains) ? explode(',', $domains) : $domains;
            if (! is_array($domains)) {
                $errors['domains'] = Config::lang_f('invalid_value_given', 'domains');
            } else {
                $allowed = is_array($definition['options']) ? $definition['options'] : [];
                $assignments = [];
                foreach ($domains as $domain) {
                    if ($domain === '') {
                        continue;
                    }
                    if (! is_string($domain) || $domain === 'ALL' || ! in_array($domain, $allowed, true)) {
                        $errors['domains'] = Config::lang_f('invalid_value_given', 'domains');
                        break;
                    }
                    $assignments[] = $domain;
                }
                $assignments = array_values(array_unique($assignments));
            }
        }

        $password = $input['password'] ?? '';
        $confirmation = $input['password2'] ?? '';
        if ($this->new || $password !== '' || $confirmation !== '') {
            if ($password === '' || ! is_string($password)) {
                $errors['password'] = Config::lang('pPassword_password_text_error');
            }
            if ($password !== $confirmation) {
                $errors['password2'] = Config::lang('pEdit_mailbox_password_text_error');
            }
        }

        return $assignments;
    }

    protected function validateScope(array &$values): void
    {
        unset($values['token'], $values['token_validity'], $values['totp_secret']);
    }

    protected function beforeSave(array &$values): bool
    {
        if ($this->new) {
            $values['token'] = '';
            $values['token_validity'] = date('Y-m-d H:i:s');
        }

        return true;
    }

    protected function afterSave(array $values): void
    {
        $this->saveAssignments((string) $this->id, $this->assignments, $values);
    }

    /**
     * @param  list<string>|null  $selected
     * @param  array<string, mixed>  $values
     */
    private function saveAssignments(string $username, ?array $selected, array $values): void
    {
        $assignments = $this->database->table('domain_admins')->where('username', $username);
        if ($selected !== null) {
            (clone $assignments)->where('domain', '<>', 'ALL')->delete();
            foreach ($selected as $domain) {
                $this->addAssignment($username, $domain);
            }
        }

        if (isset($values['superadmin'])) {
            $all = $assignments->where('domain', 'ALL');
            if ($values['superadmin'] && ! $all->exists()) {
                $domains = $this->database->table('domain');
                if (! (clone $domains)->where('domain', 'ALL')->exists()) {
                    $domains->upsert([['domain' => 'ALL', 'description' => '', 'transport' => '']], ['domain'], ['domain']);
                }
                $this->addAssignment($username, 'ALL');
            } elseif (! $values['superadmin']) {
                $all->delete();
            }
        }
    }

    private function addAssignment(string $username, string $domain): void
    {
        $this->database->table('domain_admins')->insert([
            'username' => $username,
            'domain' => $domain,
            'created' => $this->database->connection()->raw('CURRENT_TIMESTAMP'),
        ]);
    }

    protected function beforeDelete(int|string $id): bool
    {
        $this->database->table('domain_admins')->where('username', $id)->delete();

        return true;
    }

    public function resetMfa(?string $username = null): bool
    {
        $username ??= is_string($this->id) ? $this->id : null;
        if ($username === null || ! $this->authorized()) {
            return false;
        }
        $account = $this->scope()->where('username', $username);
        if (! $account->exists()) {
            return false;
        }
        $account->update(['totp_secret' => null]);

        return true;
    }

    protected function deleteAudit(array $row): array
    {
        return ['admin', (string) $this->id];
    }

    public function find(string $name): ?array
    {
        return $this->findRecord($name);
    }

    public function search(array $search = [], array $modes = [], int $limit = -1, int $offset = -1): array
    {
        return $this->records($search, $modes, $limit, $offset);
    }

    public function pages(array $search, array $modes): array
    {
        return $this->recordPages($search, $modes);
    }

    public function create(string $name, array $input): array
    {
        return $this->write($name, $input, true);
    }

    public function update(string $name, array $input): array
    {
        return $this->write($name, $input, false);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>}
     */
    private function write(string $name, array $input, bool $creating): array
    {
        if (! $this->authorized() || $creating !== ($this->new !== 0)) {
            return $this->failure([Config::lang_f('edit_not_allowed', $name)]);
        }
        $errors = [];
        if ($creating) {
            if ($this->scope()->where('username', $name)->exists()) {
                return $this->failure(['username' => Config::lang(self::ALREADY_EXISTS)]);
            }
            $error = check_email($name);
            if ($error !== '') {
                return $this->failure([$error, 'username' => Config::lang('pAdminCreate_admin_username_text_error1')]);
            }
        }
        $assignments = $this->validateInput($input, $errors);
        $values = $this->validateFields($input, $errors);
        $this->validateScope($values);
        if ($errors !== []) {
            return $this->failure($errors);
        }

        $db = $this->database->connection();
        try {
            $saved = $db->transaction(function () use ($name, $creating, $values, $assignments, $db): bool {
                if (! $this->authorized()) {
                    return false;
                }
                $now = $db->raw('CURRENT_TIMESTAMP');
                if ($creating) {
                    $this->beforeSave($values);
                    if (! $this->database->table(self::TABLE)->insert(array_replace($values, ['username' => $name, 'created' => $now, 'modified' => $now]))) {
                        return false;
                    }
                } else {
                    $account = $this->scope()->where('username', $name);
                    if ((clone $account)->lockForUpdate()->first(['username']) === null || empty($this->find($name)['_can_edit'])) {
                        return false;
                    }
                    $account->update(array_replace($values, ['modified' => $now]));
                }
                $this->saveAssignments($name, $assignments, $values);

                return true;
            }, 3);
        } catch (QueryException $error) {
            error_log('Administrator write failed. SQLSTATE: '.$error->getCode());
            $saved = false;
        }
        if (! $saved) {
            return $this->failure([Config::lang_f($creating ? 'pAdminCreate_admin_result_error' : 'pAdminEdit_admin_result_error', $name)]);
        }
        db_log('', $creating ? self::CREATE_ACTION : self::EDIT_ACTION, $name, $this->actor !== '' ? $this->actor : null);

        return ['saved' => true, 'errors' => [], 'messages' => [
            'success' => Config::lang_f($creating ? 'pAdminCreate_admin_result_success' : 'pAdminEdit_admin_result_success', $name),
        ]];
    }

    public function remove(string $name): array
    {
        try {
            $saved = $this->database->connection()->transaction(function () use ($name): bool {
                $account = $this->scope()->where('username', $name);
                if ((clone $account)->lockForUpdate()->first(['username']) === null || empty($this->find($name)['_can_delete'])) {
                    return false;
                }
                $this->beforeDelete($name);
                $this->database->table(self::TABLE)->where('username', $name)->delete();

                return true;
            }, 3);
        } catch (QueryException $error) {
            error_log('Administrator removal failed. SQLSTATE: '.$error->getCode());

            return $this->failure([Config::lang_f('pAdminEdit_admin_result_error', $name)]);
        }
        if (! $saved) {
            return $this->failure([$this->notFoundMessage()]);
        }
        db_log('admin', self::DELETE_ACTION, $name, $this->actor !== '' ? $this->actor : null);

        return ['saved' => true, 'errors' => [], 'messages' => [Config::lang_f('pDelete_delete_success', $name)]];
    }

    /** @param array<array-key, string> $errors
     * @return array{saved: false, errors: array<array-key, string>, messages: array{}}
     */
    private function failure(array $errors): array
    {
        return ['saved' => false, 'errors' => $errors, 'messages' => []];
    }

    protected function displayRow(array $row, array $dates): array
    {
        $row = parent::displayRow($row, $dates);
        $domains = $row['domains'] ?? null;
        $row['domains'] = is_string($domains) && $domains !== '' ? explode(',', $domains) : [];
        if (! empty($row['superadmin'])) {
            $row['domain_count'] = Config::lang('super_admin');
        }
        if (isset($row['totp_action'])) {
            $row['totp_action'] = (bool) $row['totp_action'];
        }

        return $row;
    }

    /** @return array{success: bool, errors: list<string>} */
    public function recover(
        string $username,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] string $totpCode,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $confirmation,
    ): array {
        if (! Config::bool('forgotten_admin_password_reset')) {
            return ['success' => false, 'errors' => [Config::lang('pPassword_code_text_error')]];
        }

        try {
            $errors = $this->database->connection()->transaction(function () use ($username, $code, $totpCode, $password, $confirmation): array {
                $query = $this->database->table('admin')->where('username', $username)->where('active', true)
                    ->where('token', '<>', '')->where('token_validity', '>', date('Y-m-d H:i:s'));
                $token = (clone $query)->lockForUpdate()->value('token');
                if ($code === '' || ! is_string($token) || ! hash_equals($token, pacrypt($code, $token, $username))) {
                    return [Config::lang('pPassword_code_text_error')];
                }

                $totp = new TotpPf('admin', new Login('admin'));
                if ($totp->usesTOTP($username) && ! $totp->checkUserTOTP($username, $totpCode)) {
                    return [Config::lang('pTotp_failed')];
                }
                if ($password === '' || $password !== $confirmation) {
                    return [Config::lang('pPassword_password_text_error')];
                }
                $policy = validate_password($password);
                if ($policy !== []) {
                    return array_values($policy);
                }

                $count = $query->where('token', $token)->update([
                    'password' => pacrypt($password, '', $username),
                    'token' => '',
                    'token_validity' => '2000-01-01 00:00:00',
                    'modified' => $this->database->connection()->raw('CURRENT_TIMESTAMP'),
                ]);

                return $count === 1 ? [] : [Config::lang('pPassword_code_text_error')];
            }, 3);
        } catch (QueryException $error) {
            error_log('Administrator password recovery failed. SQLSTATE: '.$error->getCode());

            return ['success' => false, 'errors' => [Config::lang_f('pAdminEdit_admin_result_error', $username)]];
        }
        if ($errors === []) {
            db_log('', 'edit_admin', $username);
        }

        return ['success' => $errors === [], 'errors' => $errors];
    }

    protected function saveMessage(bool $success): string
    {
        $key = match ([$this->new !== 0, $success]) {
            [true, true] => 'pAdminCreate_admin_result_success',
            [true, false] => 'pAdminCreate_admin_result_error',
            [false, true] => 'pAdminEdit_admin_result_success',
            [false, false] => 'pAdminEdit_admin_result_error',
        };

        return Config::lang_f($key, (string) $this->id);
    }
}
