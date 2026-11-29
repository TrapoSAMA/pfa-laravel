<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Form definitions derived from Postfix Admin model/AliasHandler.php. See licenses/postfixadmin.

use Illuminate\Database\Query\Builder;

final class Alias extends AccountRecord
{
    protected const TABLE = 'alias';

    protected const MODULE = 'alias';

    protected const ID_FIELD = 'address';

    protected const LABEL_FIELD = 'address';

    protected const COLUMNS = ['address', 'domain', 'goto', 'active', '__mailbox_username'];

    protected const ORDER = ['address'];

    protected const SEARCH_FIELDS = ['address', 'goto'];

    protected const FORM_CREATE_TITLE = 'pMain_create_alias';

    protected const FORM_EDIT_TITLE = 'pEdit_alias_welcome';

    protected const CREATE_BUTTON = 'add_alias';

    protected const GLOBAL_ROLE_SETTING = null;

    protected const PREFILL = ['domain'];

    protected const ALREADY_EXISTS = 'email_address_already_exists';

    protected const DOES_NOT_EXIST = 'alias_does_not_exist';

    protected const CREATE_ACTION = 'create_alias';

    protected const EDIT_ACTION = 'edit_alias';

    protected const DELETE_ACTION = 'delete_alias';

    protected const PREVALIDATED_FIELDS = ['domain', 'goto'];

    private bool $syncMailbox = false;

    private bool $inactiveOnly = false;

    private ?bool $deliverLocally = null;

    private bool $storeDefault = false;

    /** @var list<string>|null */
    private ?array $destinations = null;

    protected function recordFields(): array
    {
        if ($this->globalAdmin()) {
            /** @var list<string> $domains */
            $domains = list_domains();
            $this->domains = $domains;
        }
        $mbgoto = 1 - $this->new;

        $fields = [
            'status' => PFAHandler::pacol(0, 0, 0, 'html', '', '', '', [], 1),
            'address' => PFAHandler::pacol($this->new, 1, 1, 'mail', 'alias', 'pCreate_alias_catchall_text'),
            'localpart' => PFAHandler::pacol($this->new, 0, 0, 'text', 'alias', 'pCreate_alias_catchall_text', '',
                /* options */ [],
                /* not_in_db */ 1),
            'domain' => PFAHandler::pacol($this->new, 0, 1, 'enum', 'domain', '', '',
                /* options */ $this->domains),
            'description' => PFAHandler::pacol(1, 1, 1, 'text', 'description', ''),
            'goto' => PFAHandler::pacol(1, 1, 1, 'txtl', 'to', 'pEdit_alias_help', []),
            'goto_default' => PFAHandler::pacol($this->new, $this->new, 0, 'bool', 'alias_goto_default', '', 0,
                /* options */ ['stored' => ''],
                /* not_in_db */ 1),
            'is_mailbox' => PFAHandler::pacol(0, 0, 1, 'int', '', '', 0,
                /* options */ [],
                /* not_in_db */ 0,
                /* dont_write_to_db */ 1,
                /* select */ 'coalesce(__is_mailbox,0) as is_mailbox', 'LEFT JOIN (SELECT username AS __mailbox_username, 1 AS __is_mailbox FROM '.table_by_key('mailbox').') AS alias_mailbox ON __mailbox_username = address'),
            '__mailbox_username' => PFAHandler::pacol(0, 0, 1, 'vtxt', '', '', 0),  // filled via is_mailbox
            'goto_mailbox' => PFAHandler::pacol($mbgoto, $mbgoto, $mbgoto, 'bool', 'pEdit_alias_forward_and_store', '', 0,
                /* options */ [],
                /* not_in_db */ 1), // read_from_db_postprocess() sets the value
            'on_vacation' => PFAHandler::pacol(1, 0, 1, 'bool', 'pUsersMenu_vacation', '', 0,
                /* options */ [],
                /* not_in_db */ 1), // read_from_db_postprocess() sets the value - TODO: read active flag from vacation table instead?
            'created' => PFAHandler::pacol(0, 0, 0, 'ts', 'created', ''),
            'modified' => PFAHandler::pacol(0, 0, 1, 'ts', 'last_modified', ''),
            'active' => PFAHandler::pacol(1, 1, 1, 'bool', 'active', '', 1),
            '_can_edit' => PFAHandler::pacol(0, 0, 1, 'vnum', '', '', 0, [], 0, 0, '1 as _can_edit'),
            '_can_delete' => PFAHandler::pacol(0, 0, 1, 'vnum', '', '', 0, [], 0, 0, ($this->administratorPortal ? '1' : '0').' as _can_delete'), // read_from_db_postprocess() updates the value
        ];

        if (! $this->administratorPortal) {
            $fields['address']['editable'] = 0;
            $fields['address']['display_in_form'] = 1;
            $fields['address']['label'] = Config::lang('pOverview_mailbox_username');
            $fields['address']['desc'] = '';

            foreach (['domain', 'description', 'on_vacation', 'modified', 'active'] as $field) {
                $fields[$field]['display_in_list'] = 0;
            }
            $fields['description']['editable'] = 0;
            $fields['description']['display_in_form'] = 0;
            $fields['active']['editable'] = 0;
            $fields['active']['display_in_form'] = 0;
        }

        return $fields;
    }

    public function forMailbox(): self
    {
        $this->syncMailbox = true;

        return $this;
    }

    public function getMsg(): array
    {
        return array_replace(parent::getMsg(), ['list_header' => 'pOverview_alias_title', 'can_create' => (bool) $this->administratorPortal]);
    }

    public function webformConfig(): array
    {
        if ($this->new) {
            $this->fields['address']['display_in_form'] = 0;
            $this->fields['localpart']['display_in_form'] = 1;
            $this->fields['domain']['display_in_form'] = 1;
            $stored = $this->actor !== '' ? get_admin_pref($this->actor, 'alias_goto_default') : '';
            if ($stored !== '') {
                $this->fields['goto']['default'] = explode(',', $stored);
                $this->fields['goto_default']['options'] = ['stored' => implode(', ', explode(',', $stored))];
            }
        }
        if ($this->administratorPortal && Config::bool('show_status')) {
            $this->fields['status']['display_in_list'] = 1;
            $this->fields['status']['label'] = ' ';
        }

        return array_replace(parent::webformConfig(), [
            'listview' => $this->administratorPortal ? 'list-virtual.php' : 'users/main.php',
            'formtitle_edit' => $this->administratorPortal ? self::FORM_EDIT_TITLE : 'pUsersMenu_edit_alias',
            'user_hardcoded_field' => 'address',
        ]);
    }

    /** @param array<string, mixed> $values */
    public function mergeId(array $values): string
    {
        $local = $values['localpart'] ?? '';
        $domain = $values['domain'] ?? '';
        if (! empty($this->fields['localpart']['display_in_form']) && ! empty($this->fields['domain']['display_in_form'])) {
            return is_string($local) && $local !== '' && is_string($domain) && $domain !== '' ? $local.'@'.$domain : '';
        }

        return is_string($values['address'] ?? null) ? $values['address'] : '';
    }

    protected function authorized(): bool
    {
        if ($this->actor === '') {
            return $this->administratorPortal !== 0;
        }
        if (! $this->administratorPortal && ! Config::bool('edit_alias')) {
            return false;
        }

        return $this->database->table($this->administratorPortal ? 'admin' : 'mailbox')
            ->where('username', $this->actor)->where('active', true)->exists();
    }

    private function globalAdmin(): bool
    {
        return $this->administratorPortal !== 0 && ($this->actor === ''
            || $this->database->table('admin')->where('username', $this->actor)->where('active', true)->where('superadmin', true)->exists());
    }

    protected function scope(): Builder
    {
        $query = $this->database->table(self::TABLE);
        if (! $this->authorized()) {
            return $query->whereRaw('1 = 0');
        }

        if (! $this->administratorPortal) {
            return $query->where('address', strtolower($this->actor));
        }
        $query->whereIn('domain', $this->domains);

        return $this->globalAdmin() ? $query : $query->whereIn('domain', $this->assignmentQuery());
    }

    private function assignmentQuery(): Builder
    {
        return $this->database->table('domain_admins')->select('domain')
            ->where('username', $this->actor)->where('active', true)->where('domain', '<>', 'ALL');
    }

    private function mayCreateIn(string $domain): bool
    {
        return $this->administratorPortal !== 0 && in_array($domain, $this->domains, true)
            && ($this->globalAdmin() || $this->assignmentQuery()->where('domain', $domain)->exists());
    }

    protected function projection(bool $includeForm): Builder
    {
        $query = parent::projection($includeForm);

        return ! $includeForm && $this->administratorPortal ? $query->whereNull('__mailbox_username') : $query;
    }

    protected function initialId(string $id): string
    {
        $id = strtolower($id);

        return str_starts_with($id, '*@') ? substr($id, 1) : $id;
    }

    public function init(string $id): bool
    {
        if (! parent::init($id)) {
            return false;
        }
        $mailbox = ! empty($this->result()['is_mailbox']);
        if (isset($this->fields['goto_mailbox'])) {
            $this->fields['goto_mailbox']['editable'] = $this->fields['goto_mailbox']['display_in_form']
                = $this->fields['goto_mailbox']['display_in_list'] = (int) $mailbox;
        }
        if ($mailbox && $this->administratorPortal && ! $this->globalAdmin() && ! Config::bool('alias_control_admin')) {
            $this->errormsg[] = "Domain administrators do not have the ability to edit user's aliases (check config.inc.php - alias_control_admin)";

            return false;
        }

        return true;
    }

    protected function validNewId(): bool
    {
        $address = (string) $this->id;
        $domain = self::domainOf($address);
        $error = match (true) {
            $this->scope()->where('address', $address)->exists() => Config::lang(self::ALREADY_EXISTS),
            substr_count($address, '@') !== 1 || ! $this->mayCreateIn($domain) => Config::lang('pCreate_alias_address_text_error1'),
            default => str_starts_with($address, '@') ? '' : check_email($address),
        };
        if ($error === '' && ! $this->syncMailbox && ! $this->hasCapacity($domain)) {
            $error = Config::lang('pCreate_alias_address_text_error3');
        }
        if ($error !== '') {
            $this->errormsg['address'] = $error;
        }

        return $error === '';
    }

    private function hasCapacity(string $domain): bool
    {
        $limit = $this->database->table('domain')->where('domain', $domain)->value('aliases');
        if (! is_numeric($limit)) {
            return false;
        }
        if ((int) $limit === 0) {
            return true;
        }

        $mailbox = $this->database->table('mailbox')->where('domain', $domain)->select('username');

        return (int) $limit > $this->database->table('alias')->where('domain', $domain)->whereNotIn('address', $mailbox)->count();
    }

    protected function prepareInput(array $input): void
    {
        $this->destinations = null;
        $this->deliverLocally = null;
        $this->storeDefault = $this->new && ! empty($this->fields['goto_default']['editable']) && ! empty($input['goto_default']);
        if (! empty($this->fields['goto_mailbox']['editable']) && isset($input['goto_mailbox'])) {
            $this->deliverLocally = (bool) $input['goto_mailbox'];
        }
        $defined = $this->fields['goto'] ?? [];
        if (! $this->new && (empty($defined['editable']) || ! array_key_exists('goto', $input))) {
            return;
        }
        $raw = ! empty($defined['editable']) ? ($input['goto'] ?? $defined['default'] ?? []) : ($defined['default'] ?? []);
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n,]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            $this->errormsg['goto'] = Config::lang_f('invalid_value_given', 'goto');

            return;
        }

        $this->destinations = [];
        $errors = [];
        $address = (string) $this->id;
        foreach ($raw as $destination) {
            if (! is_string($destination)) {
                $errors[] = Config::lang_f('invalid_value_given', 'goto');

                continue;
            }
            $destination = trim($destination);
            if ($destination === '' || $destination === Vacation::aliasTarget($address)) {
                continue;
            }
            $domainForward = str_starts_with($address, '@') && str_starts_with($destination, '@');
            $target = $domainForward ? substr($destination, 1) : $destination;
            $check = $domainForward ? check_domain($target) : check_email($target);
            if ($check !== '' && ! (! $domainForward && preg_match('/^[a-z0-9]+$/D', $target))) {
                $errors[] = "$destination: $check";
            }
            $localOnly = check_localaliasonly($target);
            if ($localOnly !== '') {
                $errors[] = "$destination: $localOnly";
            }
            if (! $this->syncMailbox && strcasecmp($address, $destination) === 0) {
                $errors[] = "$destination: ".Config::lang('alias_points_to_itself');
            }
            $this->destinations[] = $destination;
        }
        if ($errors !== []) {
            $this->errormsg['goto'] = implode('   ', $errors);
        }
    }

    protected function validateScope(array &$values): void
    {
        if ($this->new) {
            $values['domain'] = self::domainOf((string) $this->id);
        }
        if (! $this->administratorPortal) {
            unset($values['active'], $values['description'], $values['domain']);
        }
        if ($this->destinations === [] && ($this->new || empty($this->result()['is_mailbox'])
            || ! ($this->deliverLocally ?? ! empty($this->result()['goto_mailbox'])))) {
            $this->errormsg['goto'] ??= Config::lang('pEdit_alias_goto_text_error1');
        }
    }

    protected function beforeSave(array &$values): bool
    {
        $address = (string) $this->id;
        if ($address === '' || ! $this->authorized()) {
            return false;
        }
        if ($this->new) {
            $domain = self::domainOf($address);
            if (! $this->mayCreateIn($domain)
                || $this->database->table('domain')->where('domain', $domain)->lockForUpdate()->first(['domain']) === null
                || (! $this->syncMailbox && ! $this->hasCapacity($domain))) {
                return false;
            }
            $values['goto'] = implode(',', array_unique($this->destinations ?? []));

            return $values['goto'] !== '';
        }

        // Lock and read the raw targets again so a vacation change made after
        // rendering the form survives a subsequent forwarding update.
        $row = $this->scope()->where('address', $address)->lockForUpdate()->first(['goto']);
        if ($row === null || ! is_string($row->goto)) {
            return false;
        }
        if ($this->destinations === null && $this->deliverLocally === null) {
            return true;
        }

        $mailbox = $this->database->table('mailbox')->where('username', $address)->exists();
        $vacationTarget = Vacation::aliasTarget($address);
        $old = explode(',', $row->goto);
        $forward = $this->destinations ?? array_values(array_diff($old, $mailbox ? [$vacationTarget, $address, ''] : [$vacationTarget, '']));
        if (in_array($vacationTarget, $old, true)) {
            $forward[] = $vacationTarget;
        }
        if ($mailbox && ($this->deliverLocally ?? in_array($address, $old, true))) {
            $forward[] = $address;
        }
        if ($forward === []) {
            $this->errormsg['goto'] = Config::lang('pEdit_alias_goto_text_error1');

            return false;
        }
        $values['goto'] = implode(',', array_unique($forward));

        return true;
    }

    protected function afterSave(array $values): void
    {
        if ($this->storeDefault && $this->actor !== '' && is_string($values['goto'] ?? null)) {
            $this->database->table('admin_preferences')->upsert([
                ['username' => $this->actor, 'pref_key' => 'alias_goto_default', 'pref_value' => $values['goto']],
            ], ['username', 'pref_key'], ['pref_value']);
        }
    }

    protected function displayRow(array $row, array $dates): array
    {
        $row = parent::displayRow($row, $dates);
        $address = is_string($row['address'] ?? null) ? $row['address'] : '';
        $targets = is_string($row['goto'] ?? null) ? explode(',', $row['goto']) : [];
        $vacation = Vacation::aliasTarget($address);
        $mailbox = ! empty($row['is_mailbox']);
        $row['on_vacation'] = (int) in_array($vacation, $targets, true);
        $row['goto_mailbox'] = (int) ($mailbox && in_array($address, $targets, true));
        $row['goto'] = array_values(array_diff($targets, $mailbox ? [$vacation, $address] : [$vacation]));
        $local = explode('@', $address, 2)[0];
        $global = $this->globalAdmin();
        $protected = ! $global && ! Config::bool('special_alias_control') && array_key_exists($local, Config::read_array('default_aliases'));
        $row['_can_edit'] = (int) (! $protected && ! empty($row['_can_edit'])
            && (! $mailbox || ! $this->administratorPortal || $global || Config::bool('alias_control_admin')));
        $row['_can_delete'] = (int) (! $protected && ! $mailbox && ! empty($row['_can_delete']) && $this->administratorPortal);
        if (! empty($this->fields['status']['display_in_list']) && Config::bool('show_status')) {
            $row['status_indicators'] = gen_show_status($address, $this->domains, true);
        }

        return $row;
    }

    public function deleteIfInactive(): bool
    {
        $this->inactiveOnly = true;
        try {
            return $this->delete();
        } finally {
            $this->inactiveOnly = false;
        }
    }

    public function delete(): bool
    {
        if (! empty($this->result()['is_mailbox'])) {
            $this->errormsg[] = Config::lang('mailbox_alias_cant_be_deleted');

            return false;
        }
        if (empty($this->result()['_can_delete'])) {
            $this->errormsg[] = Config::lang_f('protected_alias_cant_be_deleted', (string) $this->id);

            return false;
        }

        return parent::delete();
    }

    protected function beforeDelete(int|string $id): bool
    {
        return ! $this->inactiveOnly || $this->scope()->where('address', $id)->where('active', false)->exists();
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
            [true, true] => 'pCreate_alias_result_success',
            [true, false] => 'pCreate_alias_result_error',
            [false, true] => 'alias_updated',
            [false, false] => 'pEdit_alias_result_error',
        };

        return Config::lang_f($key, (string) $this->id);
    }

    private static function domainOf(string $address): string
    {
        return explode('@', $address, 2)[1] ?? '';
    }
}
