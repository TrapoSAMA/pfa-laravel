<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Form definitions derived from Postfix Admin model/DomainHandler.php. See licenses/postfixadmin.

use App\Support\DomainAliases;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class Domain extends AccountRecord implements AccountRead, AccountWrite
{
    protected const TABLE = 'domain';

    protected const MODULE = 'domain';

    protected const ID_FIELD = 'domain';

    protected const LABEL_FIELD = 'domain';

    protected const ORDER = ['domain'];

    protected const COLUMNS = ['domain'];

    protected const NONSEARCHABLE_FIELDS = ['smtp_status'];

    protected const PREVALIDATED_FIELDS = ['dns_active', 'dns_checked'];

    protected const FORM_CREATE_TITLE = 'pAdminCreate_domain_welcome';

    protected const FORM_EDIT_TITLE = 'pAdminEdit_domain_welcome';

    protected const CREATE_BUTTON = 'pAdminCreate_domain_button';

    protected const GLOBAL_ROLE_SETTING = null;

    protected const ALREADY_EXISTS = 'pAdminCreate_domain_domain_text_error';

    protected const DOES_NOT_EXIST = 'domain_does_not_exist';

    protected const CREATE_ACTION = 'create_domain';

    protected const EDIT_ACTION = 'edit_domain';

    protected const DELETE_ACTION = 'delete_domain';

    private bool $defaultAliases = false;

    protected function recordFields(): array
    {

        $super = (int) $this->canManage();

        $transp = min($super, Config::intbool('transport'));
        $editquota = min($super, Config::intbool('quota'));
        $quota = Config::intbool('quota');
        $edit_dom_q = min($super, Config::intbool('domain_quota'), $quota);
        $dom_q = min(Config::intbool('domain_quota'), $quota);
        $pwexp = min($super, Config::intbool('password_expiration'));
        $show_maxquota = $quota;
        $show_pwexp = $pwexp;
        $pwexp_label = 'password_expiration';

        if (Config::bool('domain_list_hide_maxquota')) {
            $show_maxquota = 0;
        }
        if (Config::bool('domain_list_hide_password_expiry')) {
            $show_pwexp = 0;
        }

        $query_used_domainquota = 'round(coalesce(__total_quota/'.max(1, self::numericConfig('quota_multiplier')).',0))';
        $query_display_domainquota = $query_used_domainquota;
        $mailbox_quota_select = '';
        $mailbox_quota_join = '';
        $mailbox_full_select = ', 0 as __full_mailbox_count';

        if (Config::bool('used_quotas')) {
            $mailbox_table = table_by_key('mailbox');

            if (Config::bool('new_quota_table')) {
                $quota2_table = table_by_key('quota2');
                $mailbox_quota_select = ', sum(coalesce('.$quota2_table.'.bytes,0)) as __used_quota';
                $mailbox_full_select = ', sum(case when '.$mailbox_table.'.quota > 0 and (100 * coalesce('.$quota2_table.'.bytes,0) / '.$mailbox_table.'.quota) > '.self::numericConfig('quota_level_high_pct').' then 1 else 0 end) as __full_mailbox_count';
                $mailbox_quota_join = ' left join '.$quota2_table.' on '.$mailbox_table.'.username='.$quota2_table.'.username';
            } else {
                $quota_table = table_by_key('quota');
                $mailbox_quota_select = ', sum(coalesce('.$quota_table.'.current,0)) as __used_quota';
                $mailbox_full_select = ', sum(case when '.$mailbox_table.'.quota > 0 and (100 * coalesce('.$quota_table.'.current,0) / '.$mailbox_table.'.quota) > '.self::numericConfig('quota_level_high_pct').' then 1 else 0 end) as __full_mailbox_count';
                $mailbox_quota_join = ' left join '.$quota_table.' on '.$mailbox_table.'.username='.$quota_table.'.username'
                    .' and ('.$quota_table.".path='quota/storage' or ".$quota_table.'.path is null)';
            }

            $query_display_domainquota = 'round(coalesce(__used_quota/'.max(1, self::numericConfig('quota_multiplier')).',0))';
        }

        $smtpStatus = Config::bool('smtp_active_flag');
        $smtpCount = $smtpStatus ? ', sum(case when smtp_active then 1 else 0 end) as __smtp_enabled_count' : '';

        // https://github.com/postfixadmin/postfixadmin/issues/299
        $domain_quota_default = Config::read('domain_quota_default');
        if ($domain_quota_default === null) {
            $domain_quota_default = -1;
        }

        return [
            'domain' => AccountField::define($this->new, 1, 1, 'text', 'domain', '', '', [], 0, 0, '', '', 'list-virtual.php?domain=%s'),
            'full_mailbox_count' => AccountField::define(0, 0, 1, 'vnum', '', '', '', [], 0, 0, 'coalesce(__full_mailbox_count,0) as full_mailbox_count'),
            'mfa' => AccountField::define(0, 0, 1, 'vnum', '', '', 0, [], 0, 1,
                'CASE WHEN EXISTS (SELECT 1 FROM '.table_by_key('mailbox').' AS mfa_mailbox'
                .' WHERE mfa_mailbox.domain = '.table_by_key('domain').".domain AND mfa_mailbox.totp_secret IS NOT NULL AND mfa_mailbox.totp_secret <> '') THEN 1 ELSE 0 END AS mfa"),
            'dns_active' => AccountField::define(0, 0, 1, 'bool', '', ''),
            'dns_checked' => AccountField::define(0, 0, 1, 'ts', '', '', null),
            'description' => AccountField::define($super, $super, $super, 'text', 'description', ''),

            'aliases' => AccountField::define($super, $super, 0, 'num', 'aliases', 'pAdminEdit_domain_aliases_text', Config::read('aliases')),
            'alias_count' => AccountField::define(0, 0, 1, 'vnum', '', '', '', [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ 'coalesce(__alias_count,0) - coalesce(__mailbox_count,0)  as alias_count',
                /* extrafrom */ 'left join ( select count(*) as __alias_count, domain as __alias_domain from '.table_by_key('alias').
                              ' group by domain) as __alias on domain = __alias_domain'),
            'aliases_quot' => AccountField::define(0, 0, 1, 'quot', 'aliases', '', 0, [], 0, 0, db_quota_text('__alias_count - coalesce(__mailbox_count,0)', 'aliases', 'aliases_quot')),
            '_aliases_quot_percent' => AccountField::define(0, 0, 1, 'vnum', '', '', 0, [], 0, 0, db_quota_percent('__alias_count - coalesce(__mailbox_count,0)', 'aliases', '_aliases_quot_percent')),

            'mailboxes' => AccountField::define($super, $super, 0, 'num', 'mailboxes', 'pAdminEdit_domain_aliases_text', Config::read('mailboxes')),
            'mailbox_count' => AccountField::define(0, 0, 1, 'vnum', '', '', '', [], 0, 1,
                /* select */ 'coalesce(__mailbox_count,0) as mailbox_count',
                /* extrafrom */ 'left join ( select count(*) as __mailbox_count, sum(quota) as __total_quota'.$mailbox_quota_select.$mailbox_full_select.$smtpCount.', domain as __mailbox_domain from '.table_by_key('mailbox').$mailbox_quota_join.
                              ' group by domain) as __mailbox on domain = __mailbox_domain'),
            'mailboxes_quot' => AccountField::define(0, 0, 1, 'quot', 'mailboxes', '', 0, [], 0, 0, db_quota_text('__mailbox_count', 'mailboxes', 'mailboxes_quot')),
            '_mailboxes_quot_percent' => AccountField::define(0, 0, 1, 'vnum', '', '', 0, [], 0, 0, db_quota_percent('__mailbox_count', 'mailboxes', '_mailboxes_quot_percent')),

            'maxquota' => AccountField::define($editquota, $editquota, $show_maxquota, 'num', 'pAdminEdit_domain_maxquota', 'pAdminEdit_domain_maxquota_text', Config::read('maxquota')),

            'quota' => AccountField::define($edit_dom_q, $edit_dom_q, 0, 'num', 'pAdminEdit_domain_quota', 'pAdminEdit_domain_maxquota_text', $domain_quota_default),
            'total_quota' => AccountField::define(0, 0, 1, 'vnum', '', '', '', [], 0, 0, "$query_used_domainquota AS total_quota" /* extrafrom */ /* already in mailbox_count */),
            'total_quota_used' => AccountField::define(0, 0, 1, 'vnum', '', '', '', [], 0, 0, "$query_display_domainquota AS total_quota_used" /* extrafrom */ /* already in mailbox_count */),
            'total_quot' => AccountField::define(0, 0, $dom_q, 'quot', 'pAdminList_domain_quota', '', 0, [], 0, 0, db_quota_text($query_used_domainquota, 'quota', 'total_quot')),
            '_total_quot_percent' => AccountField::define(0, 0, $dom_q, 'vnum', '', '', 0, [], 0, 0, db_quota_percent($query_display_domainquota, 'quota', '_total_quot_percent')),

            'transport' => AccountField::define($transp, $transp, $transp, 'enum', 'transport', 'pAdminEdit_domain_transport_text', Config::read('transport_default'),
                /* options */ Config::read_array('transport_options')),
            'backupmx' => AccountField::define($super, $super, 1, 'bool', 'pAdminEdit_domain_backupmx', '', 0),
            'active' => AccountField::define($super, $super, 1, 'bool', 'active', '', 1),
            'smtp_status' => AccountField::define(0, 0, (int) $smtpStatus, 'vnum', '', '', 0, [], 0, 0,
                $smtpStatus ? 'coalesce(__smtp_enabled_count,0) as smtp_status' : '0 as smtp_status'),
            'default_aliases' => AccountField::define($this->new, $this->new, 0, 'bool', 'pAdminCreate_domain_defaultaliases', '', 1, [], /* not in db */ 1),
            'created' => AccountField::define(0, 0, 0, 'ts', 'created', ''),
            'modified' => AccountField::define(0, 0, $super, 'ts', 'last_modified', ''),
            'password_expiry' => AccountField::define($super, $pwexp, $show_pwexp, 'num', $pwexp_label, 'password_expiration_desc', 365),
            '_can_edit' => AccountField::define(0, 0, 1, 'int', '', '', 0,
                /* options */ [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ (int) $this->canManage().' as _can_edit'),
            '_can_delete' => AccountField::define(0, 0, 1, 'int', '', '', 0,
                /* options */ [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ (int) $this->canManage().' as _can_delete'),
        ];
    }

    public function getMsg(): array
    {
        return array_replace(parent::getMsg(), ['can_create' => $this->canManage()]);
    }

    protected function authorized(): bool
    {
        return $this->administratorPortal !== 0 && ($this->actor === '' || $this->activeActor()->exists());
    }

    private function activeActor(): Builder
    {
        return $this->database->table('admin')->where('username', $this->actor)->where('active', true);
    }

    private function canManage(): bool
    {
        return $this->administratorPortal !== 0
            && ($this->actor === '' || $this->activeActor()->where('superadmin', true)->exists());
    }

    protected function scope(): Builder
    {
        $query = $this->database->table(self::TABLE)->where('domain', '<>', 'ALL');
        if (! $this->authorized()) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->canManage()) {
            return $query;
        }

        $assigned = $this->database->table('domain_admins')->select('domain')
            ->where('username', $this->actor)->where('active', true);

        return $query->where('active', true)->where('backupmx', false)->whereIn('domain', $assigned);
    }

    /** @return array<string, mixed>|null */
    public function find(string $name): ?array
    {
        return $this->findRecord($this->initialId($name));
    }

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     * @return array<array-key, array<string, mixed>>
     */
    public function search(array $search = [], array $modes = [], int $limit = -1, int $offset = -1): array
    {
        return $this->records($search, $modes, $limit, $offset);
    }

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     * @return list<string>
     */
    public function pages(array $search, array $modes): array
    {
        return $this->recordPages($search, $modes);
    }

    protected function initialId(string $id): string
    {
        return strtolower($id);
    }

    protected function validNewId(): bool
    {
        if (! $this->canManage()) {
            $this->errormsg[] = Config::lang_f('edit_not_allowed', (string) $this->id);

            return false;
        }

        $id = (string) $this->id;
        $error = $this->newIdError($id);
        if ($error !== '') {
            $this->errormsg['domain'] = $error;
        }

        return $error === '';
    }

    private function newIdError(string $id): string
    {
        return match (true) {
            $id === 'all' || $this->scope()->where('domain', $id)->exists() => Config::lang(self::ALREADY_EXISTS),
            $id === strtolower(Config::read_string('vacation_domain')) => Config::lang('domain_conflict_vacation_domain'),
            default => check_domain($id),
        };
    }

    /**
     * Create a domain using the actor and field definitions supplied at construction.
     *
     * @param  array<string, mixed>  $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<string, string>}
     */
    public function create(string $name, array $input): array
    {
        $domain = $this->initialId($name);
        if (! $this->new || ! $this->canManage()) {
            return ['saved' => false, 'errors' => [Config::lang_f('edit_not_allowed', $domain)], 'messages' => []];
        }
        $error = $this->newIdError($domain);
        if ($error !== '') {
            return ['saved' => false, 'errors' => ['domain' => $error], 'messages' => []];
        }

        $errors = [];
        $values = $this->validateFields($input, $errors);
        $this->validateExpiry($values, $errors);
        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'messages' => []];
        }

        $connection = $this->database->connection();
        try {
            $saved = $connection->transaction(function () use ($domain, $values, $input, $connection): bool {
                if (! $this->canManage()) {
                    return false;
                }
                $now = $connection->raw('CURRENT_TIMESTAMP');
                if (! $this->database->table(self::TABLE)->insert(array_replace($values, ['domain' => $domain, 'created' => $now, 'modified' => $now]))) {
                    return false;
                }
                if ($this->wantsDefaultAliases($input)) {
                    $this->insertDefaultAliases($domain);
                }

                return true;
            }, 3);
        } catch (QueryException $error) {
            error_log('Domain creation failed. SQLSTATE: '.$error->getCode());
            $saved = false;
        }
        if (! $saved) {
            return ['saved' => false, 'errors' => [Config::lang_f('pAdminCreate_domain_result_error', $domain)], 'messages' => []];
        }

        return $this->afterWrite($domain, self::CREATE_ACTION, 'domain_postcreation_script', 'domain_postcreate_failed', 'pAdminCreate_domain_result_success');
    }

    protected function prepareInput(array $input): void
    {
        $this->defaultAliases = false;
        if (! $this->canManage()) {
            $this->errormsg[] = Config::lang_f('edit_not_allowed', (string) $this->id);

            return;
        }
        $this->defaultAliases = $this->new !== 0 && $this->wantsDefaultAliases($input);
    }

    /** @param array<string, mixed> $input */
    private function wantsDefaultAliases(array $input): bool
    {
        $field = $this->getStruct()['default_aliases'] ?? [];
        if ($field === []) {
            return false;
        }

        return ! empty($field['editable']) ? ! empty($input['default_aliases'] ?? $field['default']) : ! empty($field['default']);
    }

    protected function validateScope(array &$values): void
    {
        $this->validateExpiry($values, $this->errormsg);
    }

    /** @param array<string, mixed> $values
     * @param  array<array-key, string>  $errors
     */
    private function validateExpiry(array &$values, array &$errors): void
    {
        if (array_key_exists('password_expiry', $values)) {
            $value = $values['password_expiry'];
            if ((! is_int($value) && ! is_string($value)) || preg_match('/^(0|[1-9][0-9]*)$/D', (string) $value) !== 1
                || (int) $value > PASSWORD_EXPIRATION_MAX_DAYS) {
                $errors['password_expiry'] = Config::lang_f('invalid_value_given', 'password_expiry');
            } else {
                $values['password_expiry'] = (int) $value;
            }
        }
    }

    protected function beforeSave(array &$values): bool
    {
        return $this->id !== null && $this->id !== '' && $this->canManage();
    }

    protected function afterSave(array $values): void
    {
        if (! $this->new || ! $this->defaultAliases) {
            return;
        }

        $this->insertDefaultAliases((string) $this->id);
    }

    private function insertDefaultAliases(string $domain): void
    {
        $timestamp = $this->database->connection()->raw('CURRENT_TIMESTAMP');
        foreach (Config::read_array('default_aliases') as $address => $goto) {
            $this->database->table('alias')->insert([
                'address' => $address.'@'.$domain,
                'goto' => str_contains($goto, '@') ? $goto : $goto.'@'.$domain,
                'domain' => $domain,
                'created' => $timestamp,
                'modified' => $timestamp,
            ]);
        }
    }

    public function save(): bool
    {
        if (! parent::save()) {
            return false;
        }

        $this->runHook($this->new ? 'domain_postcreation_script' : 'domain_postedit_script', $this->new ? 'domain_postcreate_failed' : 'domain_postedit_failed');

        return true;
    }

    protected function saveMessage(bool $success): string
    {
        $key = match ([$this->new !== 0, $success]) {
            [true, true] => 'pAdminCreate_domain_result_success',
            [true, false] => 'pAdminCreate_domain_result_error',
            [false, true] => 'domain_updated',
            [false, false] => 'pAdminEdit_domain_result_error',
        };

        return Config::lang_f($key, (string) $this->id);
    }

    protected function saveAuditDomain(array $values): string
    {
        return (string) $this->id;
    }

    protected function beforeDelete(int|string $id): bool
    {
        $domain = (string) $id;
        if (! $this->canManage()) {
            $this->errormsg[] = Config::lang_f('no_delete_permissions', $domain);

            return false;
        }
        if ($this->isAliasTarget($domain)) {
            $this->errormsg[] = Config::lang_f('delete_domain_aliasdomain_target', $domain);

            return false;
        }

        $this->deleteRelatedRows($domain);

        return true;
    }

    private function deleteRelatedRows(string $domain): void
    {
        $escaped = strtr($domain, ['!' => '!!', '%' => '!%', '_' => '!_']);
        foreach (['vacation_notification' => 'on_vacation', 'quota' => 'username', 'quota2' => 'username', 'fetchmail' => 'mailbox'] as $table => $field) {
            $this->database->table($table)->where($field, $domain)->orWhereRaw("$field LIKE ? ESCAPE '!'", ['%@'.$escaped])->delete();
        }
        foreach (['domain_admins' => 'domain', 'alias' => 'domain', 'mailbox' => 'domain', 'alias_domain' => 'alias_domain', 'vacation' => 'domain', 'log' => 'domain'] as $table => $field) {
            $this->database->table($table)->where($field, $domain)->delete();
        }

    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<string, string>}
     */
    public function update(string $name, array $input): array
    {
        $domain = $this->initialId($name);
        if ($this->new || ! $this->canManage()) {
            return $this->failedUpdate(Config::lang_f('edit_not_allowed', $domain));
        }
        $errors = [];
        $values = $this->validateFields($input, $errors);
        $this->validateExpiry($values, $errors);
        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'messages' => []];
        }

        $connection = $this->database->connection();
        try {
            $error = $connection->transaction(function () use ($domain, $values, $connection): ?string {
                $error = $this->lockWriteTarget($domain, '_can_edit', 'edit_not_allowed');
                if ($error !== null) {
                    return $error;
                }
                $this->database->table(self::TABLE)->where('domain', $domain)->update(array_replace($values, ['modified' => $connection->raw('CURRENT_TIMESTAMP')]));

                return null;
            }, 3);
        } catch (QueryException $exception) {
            error_log('Domain update failed. SQLSTATE: '.$exception->getCode());
            $error = Config::lang_f('pAdminEdit_domain_result_error', $domain);
        }

        return $error !== null
            ? $this->failedUpdate($error)
            : $this->afterWrite($domain, self::EDIT_ACTION, 'domain_postedit_script', 'domain_postedit_failed', 'domain_updated');
    }

    /** @return array{saved: bool, errors: array<array-key, string>, messages: array<string, string>} */
    public function remove(string $name): array
    {
        $domain = $this->initialId($name);
        if (! $this->canManage()) {
            return $this->failedUpdate(Config::lang_f('no_delete_permissions', $domain));
        }

        try {
            $error = $this->database->connection()->transaction(function () use ($domain): ?string {
                $error = $this->lockWriteTarget($domain, '_can_delete', 'no_delete_permissions');
                if ($error !== null) {
                    return $error;
                }
                if ($this->isAliasTarget($domain)) {
                    return Config::lang_f('delete_domain_aliasdomain_target', $domain);
                }
                $this->deleteRelatedRows($domain);
                $this->database->table(self::TABLE)->where('domain', $domain)->delete();

                return null;
            }, 3);
        } catch (QueryException $exception) {
            error_log('Domain removal failed. SQLSTATE: '.$exception->getCode());
            $error = Config::lang_f('pAdminEdit_domain_result_error', $domain);
        }

        return $error !== null
            ? $this->failedUpdate($error)
            : $this->afterWrite($domain, self::DELETE_ACTION, 'domain_postdeletion_script', 'domain_postdel_failed', 'pDelete_delete_success');
    }

    private function lockWriteTarget(string $domain, string $flag, string $denied): ?string
    {
        if (! $this->canManage()) {
            return Config::lang_f($denied, $domain);
        }
        if ($this->scope()->where('domain', $domain)->lockForUpdate()->first(['domain']) === null) {
            return Config::lang(self::DOES_NOT_EXIST);
        }
        $row = $this->projection(true)->where('domain', $domain)->first();

        return empty($row->{$flag}) ? Config::lang_f($denied, $domain) : null;
    }

    private function isAliasTarget(string $domain): bool
    {
        return Config::bool('alias_domain') && (new DomainAliases($this->database))->hasTarget($this->allDomainNames(), $domain);
    }

    /** @return array{saved: bool, errors: list<string>, messages: array<string, string>} */
    private function afterWrite(string $domain, string $action, string $script, string $warning, string $success): array
    {
        db_log($domain, $action, $domain, $this->actor !== '' ? $this->actor : null);
        $message = $this->hookWarning($script, $warning, $domain);

        return ['saved' => true, 'errors' => $message === null ? [] : [$message], 'messages' => ['success' => Config::lang_f($success, $domain)]];
    }

    /** @return array{saved: bool, errors: list<string>, messages: array<string, string>} */
    private function failedUpdate(string $error): array
    {
        return ['saved' => false, 'errors' => [$error], 'messages' => []];
    }

    /** @return list<string> */
    private function allDomainNames(): array
    {
        /** @var list<string> $domains */
        $domains = list_domains();

        return $domains;
    }

    private static function numericConfig(string $name): int
    {
        $value = Config::read($name);

        return is_numeric($value) ? (int) $value : 0;
    }

    protected function deleteAudit(array $row): array
    {
        return [(string) $this->id, (string) $this->id];
    }

    public function delete(): bool
    {
        if (! $this->canManage()) {
            $this->errormsg[] = Config::lang_f('no_delete_permissions', (string) $this->id);

            return false;
        }
        if (! parent::delete()) {
            return false;
        }

        $this->runHook('domain_postdeletion_script', 'domain_postdel_failed');

        return true;
    }

    private function runHook(string $setting, string $warning): void
    {
        $message = $this->hookWarning($setting, $warning, (string) $this->id);
        if ($message !== null) {
            $this->errormsg[] = $message;
        }
    }

    private function hookWarning(string $setting, string $warning, string $domain): ?string
    {
        $script = Config::read_string($setting);
        if ($script === '') {
            return null;
        }
        try {
            if (Exec::run($script.' '.escapeshellarg($domain).' 2>&1')->retval === 0) {
                return null;
            }
        } catch (RuntimeException) {
            // The database operation already committed.
        }

        return Config::lang($warning);
    }

    public static function canUpdateMailboxSmtp(): bool
    {
        return Config::bool('smtp_active_flag') && Config::read_string('mailbox_postedit_script') === '';
    }

    public function updateMailboxSmtp(string $domain, bool $enabled): int
    {
        if (! self::canUpdateMailboxSmtp()) {
            throw new LogicException('Bulk SMTP changes are unavailable');
        }

        return $this->database->connection()->transaction(function () use ($domain, $enabled): int {
            if ($this->scope()->where('domain', $domain)->lockForUpdate()->first(['domain']) === null) {
                throw new InvalidArgumentException('Domain outside administrator scope');
            }

            return $this->database->table('mailbox')->where('domain', $domain)->where('smtp_active', ! $enabled)->update([
                'smtp_active' => $enabled,
                'modified' => $this->database->connection()->raw('CURRENT_TIMESTAMP'),
            ]);
        }, 3);
    }

    public function updateDnsStatus(string $domain, bool $active): void
    {
        $query = $this->scope()->where('domain', $domain);
        if (! (clone $query)->exists()) {
            throw new InvalidArgumentException('Domain outside administrator scope');
        }

        $query->update(['dns_active' => $active, 'dns_checked' => date('Y-m-d H:i:s')]);
    }

    /** @return array{dns_active: int|null, dns_checked: string|null} */
    public function dnsStatus(string $domain): array
    {
        $row = $this->scope()->where('domain', $domain)->first(['dns_active', 'dns_checked']);
        if ($row === null) {
            throw new InvalidArgumentException('Domain outside administrator scope');
        }

        return [
            'dns_active' => $row->dns_active === null ? null : (int) in_array($row->dns_active, [true, 't', '1', 1], true),
            'dns_checked' => is_string($row->dns_checked) ? $row->dns_checked : null,
        ];
    }

    public function countInactiveDns(): int
    {
        return $this->scope()->where('dns_active', false)->count();
    }

    public function oldestDnsCheck(): string
    {
        $check = $this->scope()->selectRaw('CASE WHEN count(dns_checked) = count(*) THEN min(dns_checked) ELSE NULL END AS oldest_check')
            ->value('oldest_check');

        return is_string($check) ? $check : '';
    }

    /** @param array<string, scalar|null> $item */
    public function _formatted_aliases(array $item): string
    {
        return $item['alias_count'].' / '.$item['aliases'];
    }

    /** @param array<string, scalar|null> $item */
    public function _formatted_mailboxes(array $item): string
    {
        return $item['mailbox_count'].' / '.$item['mailboxes'];
    }

    /** @param array<string, scalar|null> $item */
    public function _formatted_quota(array $item): string
    {
        return $item['total_quota'].' / '.$item['quota'];
    }
}
