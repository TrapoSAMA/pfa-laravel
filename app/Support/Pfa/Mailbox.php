<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Form definitions derived from Postfix Admin model/MailboxHandler.php. See licenses/postfixadmin.

use App\Support\MailboxName;
use App\Support\MailboxScripts;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use RuntimeException;
use SensitiveParameter;

final class Mailbox extends AccountRecord
{
    protected const TABLE = 'mailbox';

    protected const MODULE = 'mailbox';

    protected const ID_FIELD = 'username';

    protected const LABEL_FIELD = 'username';

    protected const ORDER = ['username'];

    protected const COLUMNS = ['username', 'maildir', 'quota', 'domain'];

    protected const SEARCH_FIELDS = ['username'];

    protected const GLOBAL_ROLE_SETTING = null;

    protected const FORM_CREATE_TITLE = 'pCreate_mailbox_welcome';

    protected const FORM_EDIT_TITLE = 'pEdit_mailbox_welcome';

    protected const CREATE_BUTTON = 'add_mailbox';

    protected const PREFILL = ['domain'];

    protected const ALREADY_EXISTS = 'email_address_already_exists';

    protected const DOES_NOT_EXIST = 'pCreate_mailbox_username_text_error1';

    protected const CREATE_ACTION = 'create_mailbox';

    protected const EDIT_ACTION = 'edit_mailbox';

    protected const DELETE_ACTION = 'delete_mailbox';

    protected const PREVALIDATED_FIELDS = ['password', 'password2', 'domain', 'local_part', 'maildir', 'token', 'token_validity', 'password_expiry', 'totp_secret'];

    protected const WRITE_ONLY_FIELDS = ['password', 'password2', 'token', 'token_validity', 'totp_secret'];

    protected const SECRET_FIELDS = self::WRITE_ONLY_FIELDS;

    public array $taskNames = ['Help', 'Add', 'Update', 'Delete', 'View', 'Scheme', 'Resetmfa'];

    private string $plainPassword = '';

    private bool $generated = false;

    private bool $sendWelcome = false;

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function recordFields(): array
    {
        if ($this->actor !== '' && $this->activeAdmin()->where('superadmin', true)->exists()) {
            /** @var list<string> $domains */
            $domains = list_domains();
            $this->domains = $domains;
        }
        $passwordReset = (int) (Config::bool('forgotten_user_password_reset') && ! Config::read('mailbox_postpassword_script'));
        $smtpActiveFlag = (int) (Config::bool('smtp_active_flag'));
        $reset_by_sms = 0;
        if ($passwordReset && Config::read_string('sms_send_function')) {
            $reset_by_sms = 1;
        }
        $editPw = 1;
        if (! $this->new && Config::read('mailbox_postpassword_script')) {
            $editPw = 0;
        }

        $fields = [

            'username' => AccountField::define($this->new, 1, 1, 'mail', 'pEdit_mailbox_username', '', ''),
            'local_part' => AccountField::define($this->new, 0, 0, 'text', 'pEdit_mailbox_username', '', '',
                /* options */ ['legal_chars' => Config::read('username_legal_chars'), 'legal_char_warning' => Config::lang('pLegal_char_warning')]
            ),
            'domain' => AccountField::define($this->new, 0, 1, 'enum', 'domain', '', '',
                /* options */ $this->domains),
            'maildir' => AccountField::define($this->new, 0, 1, 'text', '', '', ''),
            'password' => AccountField::define($editPw, $editPw, 0, 'pass', 'password', 'pCreate_mailbox_password_text', ''),
            'password2' => AccountField::define($editPw, $editPw, 0, 'pass', 'password_again', '', '',
                /* options */ [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ 'password as password2'
            ),
            'name' => AccountField::define(1, 1, 1, 'text', 'name', 'pCreate_mailbox_name_text', ''),
            'quota' => AccountField::define(1, 1, 1, 'int', 'pEdit_mailbox_quota', 'pEdit_mailbox_quota_text', ''), // in MB
            'active' => AccountField::define(1, 1, 1, 'bool', 'active', '', 1),
            'smtp_active' => AccountField::define($smtpActiveFlag, $smtpActiveFlag, 0, 'bool', 'smtp_active', '', 1),
            'welcome_mail' => AccountField::define($this->new, $this->new, 0, 'bool', 'pCreate_mailbox_mail', '', 1,
                /* options */ [],
                /* not_in_db */ 1),
            'phone' => AccountField::define(1, $reset_by_sms, 0, 'text', 'pCreate_mailbox_phone', 'pCreate_mailbox_phone_desc', ''),
            'email_other' => AccountField::define(1, $passwordReset, 0, 'mail', 'pCreate_mailbox_email', 'pCreate_mailbox_email_desc', ''),
            'token' => AccountField::define(1, 0, 0, 'text', '', ''),
            'token_validity' => AccountField::define(1, 0, 0, 'ts', '', '', date('Y-m-d H:i:s', time())),
            'created' => AccountField::define(0, 0, 1, 'ts', 'created', ''),
            'modified' => AccountField::define(0, 0, 1, 'ts', 'last_modified', ''),
            'password_expiry' => AccountField::define(0, 0, (int) Config::bool('password_expiration'), 'ts', 'password_expiration', ''),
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
        if ($this->new) {
            $this->fields['username']['display_in_form'] = 0;
            $this->fields['local_part']['display_in_form'] = 1;
            $this->fields['domain']['display_in_form'] = 1;
            if (is_string($this->fields['domain']['default'] ?? null) && $this->fields['domain']['default'] === '' && $this->domains !== []) {
                $this->prefill('domain', $this->domains[0]);
            }
        }

        return array_replace(parent::webformConfig(), ['listview' => 'list-virtual.php']);
    }

    public function prefill(string $field, string $value): void
    {
        if ($field !== 'domain') {
            parent::prefill($field, $value);
        } elseif (in_array($value, $this->domains, true)) {
            parent::prefill($field, $value);
            $this->describeQuota($value);
        }
    }

    /** @param array<string, mixed> $values */
    public function mergeId(array $values): string
    {
        if (! empty($this->fields['local_part']['display_in_form']) && ! empty($this->fields['domain']['display_in_form'])) {
            $local = $values['local_part'] ?? '';
            $domain = $values['domain'] ?? '';

            return is_string($local) && is_string($domain) ? $local.'@'.$domain : '';
        }

        return is_string($values['username'] ?? null) ? $values['username'] : '';
    }

    protected function initialId(string $id): string
    {
        return strtolower($id);
    }

    protected function authorized(): bool
    {
        return $this->administratorPortal !== 0 && ($this->actor === '' || $this->activeAdmin()->exists());
    }

    private function activeAdmin(): Builder
    {
        return $this->database->table('admin')->where('username', $this->actor)->where('active', true);
    }

    private function domainScope(): Builder
    {
        $domain = $this->database->table('domain')->where('domain', '<>', 'ALL');
        if ($this->actor !== '' && ! $this->activeAdmin()->where('superadmin', true)->exists()) {
            $assigned = $this->database->table('domain_admins')->select('domain')->where('username', $this->actor)->where('active', true);
            $domain->whereIn('domain', $assigned)->where('active', true)->where('backupmx', false);
        }

        return $domain;
    }

    protected function scope(): Builder
    {
        $query = $this->database->table('mailbox');

        return $this->authorized() ? $query->whereIn('domain', $this->domainScope()->select('domain')) : $query->whereRaw('1 = 0');
    }

    protected function validNewId(): bool
    {
        $username = (string) $this->id;
        $domain = self::domainOf($username);
        $message = match (true) {
            $username === '' || substr_count($username, '@') !== 1 || ! $this->domainScope()->where('domain', $domain)->exists() => Config::lang(self::DOES_NOT_EXIST),
            $this->scope()->where('username', $username)->exists() ||
                $this->database->table('alias')->where('address', $username)->exists() => Config::lang(self::ALREADY_EXISTS),
            default => check_email($username),
        };
        if ($message === '' && ! $this->hasCapacity($domain)) {
            $message = Config::lang('pCreate_mailbox_username_text_error3');
        }
        if ($message !== '') {
            $this->errormsg['username'] = $message;
        }

        return $message === '';
    }

    private function hasCapacity(string $domain): bool
    {
        $limit = self::integer($this->domainScope()->where('domain', $domain)->value('mailboxes'));

        return $limit === 0 || ($limit > 0 && $this->database->table('mailbox')->where('domain', $domain)->count() < $limit);
    }

    public function init(string $id): bool
    {
        $this->plainPassword = '';
        $this->saved = [];
        if (! parent::init($id)) {
            return false;
        }

        $this->describeQuota(self::domainOf((string) $this->id));

        return true;
    }

    protected function prepareInput(array $input): void
    {
        $this->plainPassword = '';
        $this->generated = false;
        $this->sendWelcome = $this->new !== 0 && ! empty($input['welcome_mail'] ?? $this->fields['welcome_mail']['default'] ?? false);
        if (is_string($input['local_part'] ?? null) && str_contains($input['local_part'], '@')) {
            $this->errormsg['local_part'] = Config::lang('pCreate_mailbox_local_part_error');
        }
        if (empty($this->fields['password']['editable'])) {
            return;
        }

        $password = $input['password'] ?? '';
        $confirmation = $input['password2'] ?? '';
        if (! is_string($password) || $password !== $confirmation) {
            $this->errormsg['password2'] = Config::lang('pEdit_mailbox_password_text_error');

            return;
        }
        if ($password === '' && ! $this->new) {
            return;
        }
        if ($password === '' && Config::bool('generate_password')) {
            $this->generated = true;
            $this->plainPassword = generate_password();

            return;
        }
        $errors = $password === '' ? [Config::lang('pPassword_password_text_error')] : validate_password($password);
        if ($errors !== []) {
            $this->errormsg['password'] = $errors[0];

            return;
        }

        $this->plainPassword = $password;
    }

    protected function validateScope(array &$values): void
    {
        $username = (string) $this->id;
        $domain = self::domainOf($username);
        if ($this->new) {
            $values['domain'] = $domain;
            $values['local_part'] = explode('@', $username, 2)[0];
            $values['maildir'] = $this->maildir($username, $domain);
            $values['token'] = '';
            $values['token_validity'] = date('Y-m-d H:i:s');
        }
        if (array_key_exists('name', $values) && ! MailboxName::valid($values['name'])) {
            $this->errormsg['name'] = Config::lang('pUsers_name_invalid');
        }
        if (array_key_exists('quota', $values)) {
            $quota = $values['quota'];
            $error = $this->quotaError($domain, $quota === '' ? 0 : $quota);
            if ($error !== null) {
                $this->errormsg['quota'] = Config::lang($error);
            }
        }
        if ($this->errormsg !== []) {
            $this->plainPassword = '';

            return;
        }
        if ($this->plainPassword !== '') {
            $values['password'] = pacrypt($this->plainPassword, '', $username);
            $values['password_expiry'] = get_mailbox_password_expiry($domain);
        }
    }

    private function maildir(string $username, string $domain): string
    {
        $hook = Config::read('maildir_name_hook');
        if (is_callable($hook)) {
            $directory = $hook($domain, $username);
            if (is_string($directory)) {
                return $directory;
            }
        }

        if (! Config::bool('domain_path')) {
            return $username.'/';
        }

        return $domain.'/'.(Config::bool('domain_in_mailbox') ? $username : explode('@', $username, 2)[0]).'/';
    }

    protected function beforeSave(array &$values): bool
    {
        $username = (string) $this->id;
        $domain = self::domainOf($username);
        if ($username === '' || ! $this->authorized()
            || $this->domainScope()->where('domain', $domain)->lockForUpdate()->first(['domain']) === null) {
            return false;
        }
        if ($this->new && ! $this->hasCapacity($domain)) {
            $this->errormsg[] = Config::lang('pCreate_mailbox_username_text_error3');

            return false;
        }
        if (array_key_exists('quota', $values)) {
            $quota = $values['quota'] === '' ? 0 : $values['quota'];
            $error = $this->quotaError($domain, $quota);
            if ($error !== null) {
                $this->errormsg['quota'] = Config::lang($error);

                return false;
            }
            $values['quota'] = self::integer($quota) < 0 ? -1 : (int) round(self::integer($quota) * $this->quotaMultiplier());
        }

        $alias = (new Alias($this->new, $this->actor, database: $this->database))->forMailbox();
        $aliasValues = isset($values['active']) ? ['active' => $values['active']] : [];
        if ($this->new) {
            $aliasValues['goto'] = [$username];
        }
        $result = $this->new ? $alias->create($username, $aliasValues) : $alias->update($username, $aliasValues);
        if (! $result['saved']) {
            $this->errormsg = array_merge($this->errormsg, $result['errors']);

            return false;
        }

        return true;
    }

    protected function afterSave(array $values): void
    {
        $this->saved = $values;
    }

    public function save(): bool
    {
        try {
            if (! parent::save()) {
                return false;
            }
            $this->afterCommit();

            return true;
        } finally {
            $this->plainPassword = '';
        }
    }

    private function afterCommit(): void
    {
        $username = (string) $this->id;
        $domain = self::domainOf($username);
        $record = $this->database->table('mailbox')->where('username', $username)->first(['maildir', 'quota']);
        if ($record !== null) {
            $this->runChangeScript($username, $record->maildir, self::integer($record->quota));
        }

        if (! $this->new) {
            return;
        }
        if ($this->plainPassword !== '' && ($this->generated || Config::bool('show_password'))) {
            $this->infomsg[] = Config::lang('password').': '.$this->plainPassword;
        }
        $this->runScript('mailbox_postpassword_script', 'mailbox_postpassword_failed', "\0".$this->plainPassword."\0");
        if ($this->sendWelcome) {
            $email = Config::read_string('admin_email');
            $actor = $this->actor !== '' ? $this->actor : $username;
            $sent = smtp_mail(to: $username, from: $email !== '' ? $email : $actor,
                subject_or_data: Config::lang('pSendmail_subject_text'), body: Config::read_string('welcome_text'));
            if (! $sent) {
                $this->errormsg[] = Config::lang_f('pSendmail_result_error', $username);
            }
        }
        if (Config::read('create_mailbox_subdirs')) {
            error_log('PostfixAdmin no longer supports IMAP folder creation through create_mailbox_subdirs.');
        }
        if (Config::has('mailbox_postcreation_hook') && is_callable($hook = Config::read('mailbox_postcreation_hook'))) {
            $hook($username, array_replace($this->saved, [
                'username' => $username, 'domain' => $domain, 'password' => $this->plainPassword, 'welcome_mail' => $this->sendWelcome,
            ]));
        }
    }

    private function runChangeScript(string $username, mixed $maildir, int $quota): void
    {
        $setting = $this->new ? 'mailbox_postcreation_script' : 'mailbox_postedit_script';
        $warning = $this->new ? 'mailbox_postcreate_failed' : 'mailbox_postedit_failed';
        $script = Config::read_string($setting);
        if ($script !== '' && (! is_string($maildir) || ! MailboxScripts::runChange($script, $username, $maildir, $quota))) {
            $this->errormsg[] = Config::lang($warning);
        }
    }

    private function runScript(string $setting, string $warning, ?string $stdin = null): void
    {
        $script = Config::read_string($setting);
        if ($script === '') {
            return;
        }
        $username = (string) $this->id;
        try {
            if (Exec::run($script.' '.escapeshellarg($username).' '.escapeshellarg(self::domainOf($username)).' 2>&1', $stdin)->retval === 0) {
                return;
            }
        } catch (RuntimeException) {
            // The database operation already committed.
        }
        $this->errormsg[] = Config::lang($warning);
    }

    protected function beforeDelete(int|string $id): bool
    {
        foreach ([
            'fetchmail' => 'mailbox', 'vacation_notification' => 'on_vacation', 'vacation' => 'email',
            'quota' => 'username', 'quota2' => 'username', 'alias' => 'address',
            'mailbox_app_password' => 'username', 'totp_exception_address' => 'username',
        ] as $table => $column) {
            $this->database->table($table)->where($column, $id)->delete();
        }

        return true;
    }

    public function delete(): bool
    {
        if (! parent::delete()) {
            return false;
        }

        $this->runScript('mailbox_postdeletion_script', 'mailbox_postdel_failed');

        return true;
    }

    protected function deleteAudit(array $row): array
    {
        return [$this->saveAuditDomain([]), (string) $this->id];
    }

    protected function saveAuditDomain(array $values): string
    {
        return self::domainOf((string) $this->id);
    }

    protected function saveMessage(bool $success): string
    {
        $key = match ([$this->new !== 0, $success]) {
            [true, true] => 'pCreate_mailbox_result_success',
            [true, false] => 'pCreate_mailbox_result_error',
            [false, true] => 'mailbox_updated',
            [false, false] => 'mailbox_update_failed',
        };

        return Config::lang_f($key, (string) $this->id);
    }

    protected function displayRow(array $row, array $dates): array
    {
        $row = parent::displayRow($row, $dates);
        $row['quotabytes'] = self::integer($row['quota'] ?? -1);
        $row['quota'] = $row['quotabytes'] < 0 ? -1 : divide_quota($row['quotabytes']);
        if (Config::bool('password_expiration') && is_string($row['domain'] ?? null)) {
            $raw = $row['_password_expiry'] ?? $row['password_expiry'] ?? null;
            if (mailbox_password_expiration_is_never($raw, get_password_expiration_value($row['domain']))) {
                $row['password_expiry'] = Config::lang('password_expiration_never');
            }
        }
        if (isset($row['totp_action'])) {
            $row['totp_action'] = (bool) $row['totp_action'];
        }

        return $row;
    }

    private function describeQuota(string $domain): void
    {
        if (! isset($this->fields['quota']) || $domain === '') {
            return;
        }
        $max = 0;
        if (Config::bool('quota')) {
            $row = $this->domainScope()->where('domain', $domain)->first(['maxquota', 'quota']);
            $max = self::integer($row->maxquota ?? 0);
            $total = self::integer($row->quota ?? 0);
            if (Config::bool('domain_quota') && $total > 0) {
                $remaining = $total - $this->otherQuota($domain, (string) $this->id);
                $max = $max === 0 ? $remaining : min($remaining, $max);
            }
        }
        $this->fields['quota']['desc'] = match (true) {
            $max === 0 => Config::lang('mb_max_unlimited'),
            $max < 0 => Config::lang('mb_max_disabled'),
            default => Config::lang_f('mb_max', (string) $max),
        };
    }

    private function quotaError(string $domain, mixed $requested): ?string
    {
        if (! is_numeric($requested) || (float) $requested < -1 || (float) $requested >= PHP_INT_MAX / $this->quotaMultiplier() || floor((float) $requested) !== (float) $requested) {
            return 'pEdit_mailbox_quota_text_error';
        }
        if (! Config::bool('quota')) {
            return null;
        }
        $row = $this->domainScope()->where('domain', $domain)->first(['maxquota', 'quota']);
        $quota = (int) $requested;
        $max = self::integer($row->maxquota ?? 0);
        if (($max > 0 && $quota === 0) || ($max !== 0 && $quota > $max)) {
            return 'pEdit_mailbox_quota_text_error';
        }
        $total = self::integer($row->quota ?? 0);
        if (Config::bool('domain_quota') && $total > 0 && ($quota === 0 || $quota + $this->otherQuota($domain, (string) $this->id) > $total)) {
            return 'pEdit_mailbox_domain_quota_text_error';
        }

        return null;
    }

    private function otherQuota(string $domain, string $username): int
    {
        $sum = $this->database->table('mailbox')->where('domain', $domain)->where('username', '<>', $username)->sum('quota');

        return self::integer(divide_quota(self::integer($sum)));
    }

    private function quotaMultiplier(): float
    {
        $value = Config::read('quota_multiplier');

        return is_numeric($value) && (float) $value > 0 ? (float) $value : 1;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function domainOf(string $username): string
    {
        return explode('@', $username, 2)[1] ?? '';
    }

    public function resetMfa(): bool
    {
        if ($this->id === null || ! $this->scope()->where('username', $this->id)->exists()) {
            return false;
        }
        $this->scope()->where('username', $this->id)->update(['totp_secret' => null]);

        return true;
    }

    /** @return array{success: bool, errors: list<string>} */
    public function recover(
        string $username,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] string $totpCode,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $confirmation,
    ): array {
        if (! Config::bool('forgotten_user_password_reset') || Config::read_string('mailbox_postpassword_script') !== '') {
            return ['success' => false, 'errors' => [Config::lang('pPassword_code_text_error')]];
        }

        try {
            $errors = $this->database->connection()->transaction(function () use ($username, $code, $totpCode, $password, $confirmation): array {
                $query = $this->database->table('mailbox')->where('username', $username)->where('active', true)
                    ->where('token', '<>', '')->where('token_validity', '>', date('Y-m-d H:i:s'));
                $token = (clone $query)->lockForUpdate()->value('token');
                if ($code === '' || ! is_string($token) || ! hash_equals($token, pacrypt($code, $token, $username))) {
                    return [Config::lang('pPassword_code_text_error')];
                }
                $totp = new TotpPf('mailbox', new Login('mailbox'));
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
                    'password_expiry' => get_mailbox_password_expiry(self::domainOf($username)),
                    'token' => '',
                    'token_validity' => '2000-01-01 00:00:00',
                    'modified' => $this->database->connection()->raw('CURRENT_TIMESTAMP'),
                ]);

                return $count === 1 ? [] : [Config::lang('pPassword_code_text_error')];
            }, 3);
        } catch (QueryException $error) {
            error_log('Mailbox password recovery failed. SQLSTATE: '.$error->getCode());

            return ['success' => false, 'errors' => [Config::lang_f('mailbox_update_failed', $username)]];
        }
        if ($errors === []) {
            db_log(self::domainOf($username), 'edit_mailbox', $username);
            $row = $this->database->table('mailbox')->where('username', $username)->first(['maildir', 'quota']);
            if ($row !== null) {
                $this->runChangeScript($username, $row->maildir, self::integer($row->quota));
            }
        }

        return ['success' => $errors === [], 'errors' => $errors];
    }

    /**
     * @param  list<string>  $domains  The caller's selected, authorized domains.
     * @param  array<string, string>  $filters
     * @return array{list<array<string, mixed>>}|array{list<array<string, mixed>>, list<string>, int, bool}
     */
    public function overview(array $domains, string $domain, array $filters, ?int $size, int $requested, ?string $status): array
    {
        /** @var list<string> $available */
        $available = $this->authorized() ? $this->domainScope()->pluck('domain')->all() : [];
        $domains = array_values(array_intersect($domains, $available));
        if ($domains === [] || ($domain !== '*' && ! in_array($domain, $domains, true))) {
            return $size === null ? [[]] : [[], [], 0, false];
        }

        $mailbox = table_by_key('mailbox');
        $select = "$mailbox.username, $mailbox.name, $mailbox.active, $mailbox.quota, $mailbox.modified";
        if (Config::bool('smtp_active_flag')) {
            $select .= ", $mailbox.smtp_active";
        }
        $select .= ", CASE WHEN $mailbox.totp_secret IS NOT NULL AND $mailbox.totp_secret <> '' THEN 1 ELSE 0 END AS mfa";
        $from = "FROM $mailbox";
        $params = [];
        $conditions = [];
        $alias = table_by_key('alias');
        $includeAliases = Config::bool('alias_control_admin');

        if ($includeAliases) {
            $select .= ", $alias.goto";
            $from .= " LEFT JOIN $alias ON $mailbox.username = $alias.address";
        }
        if (Config::bool('password_expiration')) {
            $domainsTable = table_by_key('domain');
            $select .= ", $mailbox.password_expiry, $domainsTable.password_expiry AS domain_expiry";
            $from .= " LEFT JOIN $domainsTable ON $mailbox.domain = $domainsTable.domain";
        }
        if (Config::bool('vacation_control_admin') && Config::bool('vacation')) {
            $vacation = table_by_key('vacation');
            $select .= ", $vacation.active AS vacation_active";
            $from .= " LEFT JOIN $vacation ON $mailbox.username = $vacation.email";
        }
        if (Config::bool('used_quotas')) {
            $newTable = Config::bool('new_quota_table');
            $quota = table_by_key($newTable ? 'quota2' : 'quota');
            $select .= $newTable ? ", $quota.bytes AS used_quota" : ", $quota.current AS used_quota";
            $from .= " LEFT JOIN $quota ON $mailbox.username = $quota.username";
            if (! $newTable) {
                $conditions[] = "($quota.path = 'quota/storage' OR $quota.path IS NULL)";
            }
        }
        if ($domain !== '*') {
            $conditions[] = "$mailbox.domain = :domain";
            $params['domain'] = $domain;
        } else {
            $conditions[] = db_in_clause("$mailbox.domain", $domains, $params);
        }
        if ($status !== null) {
            $conditions[] = "$mailbox.active = :mailbox_status";
            $params['mailbox_status'] = $status === 'active';
        }
        if (isset($filters['username'])) {
            $conditions[] = "$mailbox.username = :filter_username";
            $params['filter_username'] = $filters['username'];
        }
        if (isset($filters['active'])) {
            $conditions[] = "$mailbox.active = :filter_active";
            $params['filter_active'] = $filters['active'] === '1';
        }
        if (isset($filters['_'])) {
            $search = $filters['_'];
            $like = db_pgsql() ? 'ILIKE' : 'LIKE';
            $match = "$mailbox.username $like :username OR $mailbox.name $like :name";
            $params['username'] = $params['name'] = '%'.$search.'%';
            if ($includeAliases) {
                $match .= " OR $alias.goto $like :goto";
                $params['goto'] = '%'.$search.'%';
            }
            $conditions[] = "($match)";
        }

        $query = $from.' WHERE '.implode(' AND ', $conditions);
        $order = "ORDER BY $mailbox.username";
        if ($size === null) {
            /** @var list<array<string, mixed>> $rows */
            $rows = db_query_all("SELECT $select $query $order", $params);

            return [$rows];
        }
        /** @var list<string> $pages */
        $pages = create_page_browser("$mailbox.username", "$query $order", $params);
        $offset = min(max(0, count($pages) - 1), intdiv(max(0, $requested), $size)) * $size;
        $showMfa = db_query_one("SELECT 1 $query AND $mailbox.totp_secret IS NOT NULL AND $mailbox.totp_secret <> '' LIMIT 1", $params) !== null;
        /** @var list<array<string, mixed>> $rows */
        $rows = db_query_all("SELECT $select $query $order LIMIT $size OFFSET $offset", $params);

        $showStatus = Config::bool('show_status');
        $delimiter = Config::read_string('recipient_delimiter');
        $vacationTarget = Config::bool('vacation') ? '@'.Config::read_string('vacation_domain') : null;
        foreach ($rows as &$row) {
            $username = $row['username'];
            if (! is_string($username)) {
                continue;
            }
            if ($showStatus) {
                $row['status_indicators'] = gen_show_status($username, $domains, true);
            }
            if ($includeAliases) {
                $row['goto_mailbox'] = false;
                $row['goto_other'] = [];
                foreach (explode(',', is_string($row['goto'] ?? null) ? $row['goto'] : '') as $destination) {
                    if ($destination === $username
                        || recipient_delimiter_base_address($destination, $delimiter) === $username) {
                        $row['goto_mailbox'] = true;
                    } elseif ($destination !== '' && ($vacationTarget === null || ! str_ends_with($destination, $vacationTarget))) {
                        $row['goto_other'][] = $destination;
                    }
                }
            }
        }
        unset($row);

        return [$rows, $pages, $offset, $showMfa];
    }
}
