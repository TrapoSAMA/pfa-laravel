<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\PostfixAdminDatabase;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/** Delivery preferences of an existing mailbox. Its lifecycle belongs to Mailbox. */
final class MailboxForwarding extends AddressRouting
{
    protected const MODULE = 'forwarding';

    protected const FORM_EDIT_TITLE = 'pEdit_alias_welcome';

    protected const DOES_NOT_EXIST = 'pCreate_mailbox_username_text_error1';

    protected const PREVALIDATED_FIELDS = ['goto'];

    public array $taskNames = ['Help', 'Update', 'View', 'Scheme'];

    /** Resolve old links and existing API paths without granting access to the mailbox. */
    public static function isMailbox(string $address): bool
    {
        return (new PostfixAdminDatabase)->table('mailbox')
            ->where('username', strtolower($address))->exists();
    }

    public static function userEnabled(): bool
    {
        return Config::bool('edit_user_forwarding');
    }

    public static function adminEnabled(bool $global): bool
    {
        return Config::bool($global ? 'alias_control' : 'alias_control_admin');
    }

    protected function recordFields(): array
    {
        $admin = $this->administratorPortal;
        $fields = [
            'address' => AccountField::define(0, 1, 1, 'mail', 'To_Mailbox', ''),
            'goto' => AccountField::define(1, 1, 1, 'txtl', 'to', 'pEdit_alias_help', [], not_in_db: 1),
            'goto_mailbox' => AccountField::define(1, 1, 1, 'bool', 'pEdit_alias_forward_and_store', '', 1, not_in_db: 1),
            'active' => AccountField::define($admin, $admin, $admin, 'bool', 'mailbox_forwarding_active', '', 1),
            '_can_delete' => AccountField::define(0, 0, 1, 'vnum', '', '', 0, dont_write_to_db: 1, select: '0 as _can_delete'),
        ];
        if ($admin && Config::bool('alias_domain')) {
            $fields['active']['desc'] = Config::lang('mailbox_forwarding_warning');
            $fields['active']['warning'] = true;
        }

        return $fields;
    }

    public function webformConfig(): array
    {
        return array_replace(parent::webformConfig(), [
            'listview' => $this->administratorPortal ? 'list-virtual.php' : 'users/main.php',
            'user_hardcoded_field' => 'address',
            'disable_edit_form' => (bool) $this->new,
        ]);
    }

    protected function scope(): Builder
    {
        $routes = $this->database->table(self::TABLE);
        $accounts = $this->database->table('mailbox')->select('username');
        if (! $this->administratorPortal) {
            if ($this->actor === '' || ! self::userEnabled()) {
                return $routes->whereRaw('1 = 0');
            }
            $accounts->where('username', $this->actor)->where('active', true);
        } elseif ($this->actor !== '') {
            $scope = new DomainScope($this->actor, $this->database);
            if (! self::adminEnabled($scope->global())) {
                return $routes->whereRaw('1 = 0');
            }
            $accounts->whereIn('domain', $scope->domains()->select('domain'));
        }

        return $routes->whereIn('address', $accounts);
    }

    protected function displayRow(array $row, array $dates): array
    {
        $row = parent::displayRow($row, $dates);
        /** @var list<string> $targets */
        $targets = $row['goto'];
        $address = is_string($row['address']) ? $row['address'] : '';
        $row['goto_mailbox'] = (int) in_array($address, $targets, true);
        $row['goto'] = array_values(array_diff($targets, [$address]));

        return $row;
    }

    public function create(string $name, array $input): array
    {
        return $this->writeFailure([Config::lang_f('edit_not_allowed', $name)]);
    }

    public function remove(string $name): array
    {
        return $this->writeFailure([Config::lang('mailbox_alias_cant_be_deleted')]);
    }

    public function update(string $name, array $input): array
    {
        $address = $this->initialId($name);
        $errors = [];
        $forward = $this->parseDestinations($address, $input, $errors);
        foreach ($forward ?? [] as $target) {
            if (str_starts_with($target, '*@') || str_starts_with($target, '@')) {
                $errors['goto'] = Config::lang_f('invalid_value_given', 'goto');
                break;
            }
        }
        $flags = [];
        foreach (['goto_mailbox', 'active'] as $flag) {
            if (($flag === 'active' && ! $this->administratorPortal) || empty($this->fields[$flag]['editable']) || ! array_key_exists($flag, $input)) {
                continue;
            }
            if (! in_array($input[$flag], [true, false, '1', '0', 1, 0], true)) {
                $errors[$flag] = Config::lang_f('invalid_value_given', $flag);
            } else {
                $flags[$flag] = (bool) $input[$flag];
            }
        }
        if ($errors !== []) {
            return $this->writeFailure($errors);
        }
        if ($this->new || ($forward === null && $flags === [])) {
            return $this->writeFailure([Config::lang_f('edit_not_allowed', $address)]);
        }

        $db = $this->database->connection();
        try {
            $saved = $db->transaction(function () use ($address, $forward, $flags, $db): bool {
                $route = $this->scope()->where('address', $address);
                if ((clone $route)->lockForUpdate()->first(['address']) === null || empty($this->find($address)['_can_edit'])) {
                    return false;
                }

                if ($forward !== null || isset($flags['goto_mailbox'])) {
                    $store = new AliasDestinations($this->database);
                    $old = $store->forAddress($address);
                    $vacation = Vacation::aliasTarget($address);
                    $targets = $forward ?? array_values(array_diff($old, [$address, $vacation]));
                    // Clearing the last forward must never leave a mailbox without delivery.
                    if ($targets === [] || ($flags['goto_mailbox'] ?? in_array($address, $old, true))) {
                        $targets[] = $address;
                    }
                    if (in_array($vacation, $old, true)) {
                        $targets[] = $vacation;
                    }
                    $store->sync($address, $targets, $old);
                }
                $route->update(array_intersect_key($flags, ['active' => true]) + ['modified' => $db->raw('CURRENT_TIMESTAMP')]);

                return true;
            }, 3);
        } catch (QueryException $error) {
            error_log('Mailbox forwarding update failed. SQLSTATE: '.$error->getCode());

            return $this->writeFailure([Config::lang_f('mailbox_update_failed', $address)]);
        }
        if (! $saved) {
            return $this->writeFailure([Config::lang_f('edit_not_allowed', $address)]);
        }
        $this->logRoute(explode('@', $address, 2)[1], 'edit_mailbox', $address);

        return ['saved' => true, 'errors' => [], 'messages' => ['success' => Config::lang_f('mailbox_updated', $address)]];
    }
}
