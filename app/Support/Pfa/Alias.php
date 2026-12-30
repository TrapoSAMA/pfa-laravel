<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Form definitions derived from Postfix Admin model/AliasHandler.php. See licenses/postfixadmin.

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

final class Alias extends AddressRouting
{
    protected const MODULE = 'alias';

    protected const SEARCH_FIELDS = ['address', 'goto'];

    protected const FORM_CREATE_TITLE = 'pMain_create_alias';

    protected const FORM_EDIT_TITLE = 'edit_address_alias';

    protected const CREATE_BUTTON = 'add_alias';

    protected const PREFILL = ['domain'];

    protected const ALREADY_EXISTS = 'email_address_already_exists';

    protected const DOES_NOT_EXIST = 'alias_does_not_exist';

    protected const CREATE_ACTION = 'create_alias';

    protected const EDIT_ACTION = 'edit_alias';

    protected const DELETE_ACTION = 'delete_alias';

    protected const PREVALIDATED_FIELDS = ['domain', 'goto'];

    protected function recordFields(): array
    {
        if ($this->globalAdmin()) {
            /** @var list<string> $domains */
            $domains = list_domains();
            $this->domains = $domains;
        }

        $fields = [
            'status' => AccountField::define(0, 0, 0, 'html', '', '', '', [], 1),
            'address' => AccountField::define($this->new, 1, 1, 'mail', 'alias', $this->new ? 'pCreate_alias_catchall_text' : ''),
            'localpart' => AccountField::define($this->new, 0, 0, 'text', 'alias', 'pCreate_alias_catchall_text', '',
                /* options */ [],
                /* not_in_db */ 1),
            'domain' => AccountField::define($this->new, 0, 1, 'enum', 'domain', '', '',
                /* options */ $this->domains),
            'description' => AccountField::define(1, 1, 1, 'text', 'description', ''),
            'goto' => AccountField::define(1, 1, 1, 'txtl', 'to', 'pEdit_alias_help', [], not_in_db: 1),
            'goto_default' => AccountField::define($this->new, $this->new, 0, 'bool', 'alias_goto_default', '', 0,
                /* options */ ['stored' => ''],
                /* not_in_db */ 1),
            'on_vacation' => AccountField::define(1, 0, 1, 'bool', 'pUsersMenu_vacation', '', 0,
                /* options */ [],
                /* not_in_db */ 1), // read_from_db_postprocess() sets the value - TODO: read active flag from vacation table instead?
            'created' => AccountField::define(0, 0, 0, 'ts', 'created', ''),
            'modified' => AccountField::define(0, 0, 1, 'ts', 'last_modified', ''),
            'active' => AccountField::define(1, 1, 1, 'bool', 'active', '', 1),
            '_can_edit' => AccountField::define(0, 0, 1, 'vnum', '', '', 0, [], 0, 0, '1 as _can_edit'),
            '_can_delete' => AccountField::define(0, 0, 1, 'vnum', '', '', 0, [], 0, 0, ($this->administratorPortal ? '1' : '0').' as _can_delete'), // read_from_db_postprocess() updates the value
        ];

        if ($this->administratorPortal && Config::bool('alias_domain')) {
            $fields['active']['desc'] = Config::lang('pEdit_alias_active_warning');
            $fields['active']['warning'] = true;
        }

        return $fields;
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
            'listview' => 'list-virtual.php',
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
        return $this->administratorPortal !== 0 && ($this->actor === '' || (new DomainScope($this->actor, $this->database))->active());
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

        $query->whereNotIn('address', $this->database->table('mailbox')->select('username'));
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

    protected function filtered(array $search, array $modes): Builder
    {
        $term = $search['_'] ?? null;
        $target = $search['goto'] ?? null;
        unset($search['_'], $search['goto']);
        $query = parent::filtered($search, $modes);
        $destinations = new AliasDestinations($this->database);
        if ($term !== null) {
            $pattern = '%'.$term.'%';
            $query->where(fn (Builder $q) => $q->where('address', 'like', $pattern)
                ->orWhereIn('address', $destinations->matching('like', $pattern)));
        }
        if ($target !== null) {
            $mode = $modes['goto'] ?? '=';
            $matches = match ($mode) {
                'CONT' => $destinations->matching('like', '%'.$target.'%'),
                'NULL', 'NOTNULL' => $this->database->table('alias_destination')->select('address'),
                '!=', '<>' => $destinations->matching('=', (string) $target),
                '=', 'LIKE', '<', '<=', '>', '>=' => $destinations->matching($mode, (string) $target),
                default => throw new \InvalidArgumentException('Unsupported alias search mode.'),
            };
            if (in_array($mode, ['NULL', '!=', '<>'], true)) {
                $query->whereNotIn('address', $matches);
            } else {
                $query->whereIn('address', $matches);
            }
        }

        return $query;
    }

    protected function initialId(string $id): string
    {
        $id = strtolower($id);

        return str_starts_with($id, '*@') ? substr($id, 1) : $id;
    }

    public function writeTargetErrors(string $id): array
    {
        if (! $this->new) {
            return parent::writeTargetErrors($id);
        }
        if (! $this->authorized()) {
            return [Config::lang_f('edit_not_allowed', $id)];
        }
        $address = $this->initialId($id);
        $error = $this->creationError($address, self::domainOf($address));

        return $error === '' ? [] : ['address' => $error];
    }

    private function creationError(string $address, string $domain): string
    {
        $error = match (true) {
            $this->database->table(self::TABLE)->where('address', $address)->exists()
                || $this->database->table('mailbox')->where('username', $address)->exists() => Config::lang(self::ALREADY_EXISTS),
            substr_count($address, '@') !== 1 || ! $this->mayCreateIn($domain) => Config::lang('pCreate_alias_address_text_error1'),
            default => str_starts_with($address, '@') ? '' : check_email($address),
        };
        if ($error === '' && ! $this->hasCapacity($domain)) {
            $error = Config::lang('pCreate_alias_address_text_error3');
        }

        return $error;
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

        return (int) $limit > $this->database->table(self::TABLE)->where('domain', $domain)->whereNotIn('address', $mailbox)->count();
    }

    private function savePreference(string $goto): void
    {
        $this->database->table('admin_preferences')->upsert([
            ['username' => $this->actor, 'pref_key' => 'alias_goto_default', 'pref_value' => $goto],
        ], ['username', 'pref_key'], ['pref_value']);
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
        $address = $this->initialId($name);
        $domain = self::domainOf($address);
        $failure = Config::lang_f($creating ? 'pCreate_alias_result_error' : 'pEdit_alias_result_error', $address);
        if (! $this->authorized() || $creating !== ($this->new !== 0)) {
            return $this->writeFailure([$failure]);
        }
        if ($creating && ($error = $this->creationError($address, $domain)) !== '') {
            return $this->writeFailure(['address' => $error]);
        }
        $errors = [];
        $destinations = $this->parseDestinations($address, $input, $errors);
        if ($creating && $destinations === []) {
            $errors['goto'] ??= Config::lang('pEdit_alias_goto_text_error1');
        }
        $values = $this->validateFields($input, $errors);
        if ($errors !== []) {
            return $this->writeFailure($errors);
        }

        $db = $this->database->connection();
        try {
            $error = $db->transaction(function () use ($creating, $address, $domain, $input, $values, $destinations, $db, $failure): ?string {
                $now = $db->raw('CURRENT_TIMESTAMP');
                if ($creating) {
                    if (! $this->mayCreateIn($domain)
                        || $this->database->table('domain')->where('domain', $domain)->lockForUpdate()->first(['domain']) === null
                        || ! $this->hasCapacity($domain)) {
                        return $failure;
                    }
                    if (! $this->database->table(self::TABLE)->insert(array_replace($values, [
                        'address' => $address, 'domain' => $domain, 'created' => $now, 'modified' => $now,
                    ]))) {
                        return $failure;
                    }
                    (new AliasDestinations($this->database))->sync($address, $destinations ?? []);
                    if ($this->actor !== '' && ! empty($this->fields['goto_default']['editable']) && ! empty($input['goto_default'])) {
                        $this->savePreference(implode(',', array_unique($destinations ?? [])));
                    }

                    return null;
                }

                $query = $this->scope()->where('address', $address);
                $locked = (clone $query)->lockForUpdate()->value('address');
                $row = $this->find($address);
                if (! is_string($locked) || $row === null || empty($row['_can_edit'])) {
                    return Config::lang_f('edit_not_allowed', $address);
                }
                if ($destinations !== null) {
                    if ($destinations === []) {
                        return Config::lang('pEdit_alias_goto_text_error1');
                    }
                    $store = new AliasDestinations($this->database);
                    $old = $store->forAddress($address);
                    $store->sync($address, $destinations, array_values(array_diff($old, [Vacation::aliasTarget($address)])));
                }
                $query->update(array_replace($values, ['modified' => $now]));

                return null;
            }, 3);
        } catch (QueryException $exception) {
            error_log('Alias write failed. SQLSTATE: '.$exception->getCode());
            $error = $failure;
        }
        if ($error !== null) {
            return $this->writeFailure([$error]);
        }

        db_log($domain, $creating ? self::CREATE_ACTION : self::EDIT_ACTION, $address, $this->actor !== '' ? $this->actor : null);

        return ['saved' => true, 'errors' => [], 'messages' => ['success' => Config::lang_f($creating ? 'pCreate_alias_result_success' : 'alias_updated', $address)]];
    }

    public function remove(string $name, bool $inactiveOnly = false): array
    {
        $address = $this->initialId($name);
        try {
            $error = $this->database->connection()->transaction(function () use ($address, $inactiveOnly): ?string {
                $query = $this->scope()->where('address', $address);
                if ((clone $query)->lockForUpdate()->first(['address']) === null) {
                    return Config::lang(self::DOES_NOT_EXIST);
                }
                $row = $this->findRecord($address);
                if (empty($row['_can_delete'])) {
                    return Config::lang_f('protected_alias_cant_be_deleted', $address);
                }
                if ($inactiveOnly) {
                    $query->where('active', false);
                }

                return $query->delete() === 1 ? null : Config::lang(self::DOES_NOT_EXIST);
            }, 3);
        } catch (QueryException $exception) {
            error_log('Alias removal failed. SQLSTATE: '.$exception->getCode());
            $error = Config::lang(self::DOES_NOT_EXIST);
        }
        if ($error !== null) {
            return $this->writeFailure([$error]);
        }
        db_log(self::domainOf($address), self::DELETE_ACTION, $address, $this->actor !== '' ? $this->actor : null);

        return ['saved' => true, 'errors' => [], 'messages' => [Config::lang_f('pDelete_delete_success', $address)]];
    }

    protected function displayRow(array $row, array $dates): array
    {
        $row = parent::displayRow($row, $dates);
        $address = is_string($row['address'] ?? null) ? $row['address'] : '';
        $local = explode('@', $address, 2)[0];
        $global = $this->globalAdmin();
        $protected = ! $global && ! Config::bool('special_alias_control') && array_key_exists($local, Config::read_array('default_aliases'));
        $row['_can_edit'] = (int) (! $protected && ! empty($row['_can_edit']));
        $row['_can_delete'] = (int) (! $protected && ! empty($row['_can_delete']));
        if (! empty($this->fields['status']['display_in_list']) && Config::bool('show_status')) {
            $row['status_indicators'] = gen_show_status($address, $this->domains, true);
        }

        return $row;
    }

    private static function domainOf(string $address): string
    {
        return explode('@', $address, 2)[1] ?? '';
    }
}
