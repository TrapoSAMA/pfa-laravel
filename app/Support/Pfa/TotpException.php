<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Database\Query\Builder;
use RuntimeException;

final class TotpException extends AccountRecord
{
    protected const TABLE = 'totp_exception_address';

    protected const MODULE = 'totpexception';

    protected const LABEL_FIELD = 'ip';

    protected const ORDER = ['username', 'ip', 'id'];

    protected const FORM_CREATE_TITLE = 'pTotp_exceptions_welcome';

    protected const FORM_EDIT_TITLE = 'pTotp_exceptions_welcome';

    protected const CREATE_BUTTON = 'pTotp_exceptions_add';

    protected const GLOBAL_ROLE_SETTING = null;

    protected const ALREADY_EXISTS = 'pTotp_exception_result_error';

    protected const DOES_NOT_EXIST = 'pTotp_exception_result_error';

    protected const CREATE_ACTION = 'add_totp_exception';

    protected const EDIT_ACTION = 'edit_totp_exception';

    protected const DELETE_ACTION = 'delete_totp_exception';

    protected const SAVE_ERROR = 'pTotp_exception_result_error';

    protected const SAVE_SUCCESS = 'pTotp_exception_result_success';

    protected const PREVALIDATED_FIELDS = ['password_current'];

    protected const WRITE_ONLY_FIELDS = ['password_current'];

    private bool $dedicated = false;

    private bool $dedicatedList = false;

    /** @var array{global: bool, domains: list<string>}|null */
    private ?array $listScope = null;

    private ?string $target = null;

    private string $ip = '';

    protected function recordFields(): array
    {
        $admin = $this->administratorPortal;

        return [
            'password_current' => PFAHandler::pacol(1, 1, 0, 'pass', 'pPassword_password_current', '', not_in_db: 1),
            'id' => PFAHandler::pacol(0, 0, 1, 'num', 'pFetchmail_field_id', '', dont_write_to_db: 1),
            'username' => PFAHandler::pacol($admin, $admin, 1, 'text', 'pTotp_exceptions_user', ''),
            'ip' => PFAHandler::pacol(1, 1, 1, 'text', 'pTotp_exceptions_address', ''),
            'description' => PFAHandler::pacol(1, 1, 1, 'text', 'pTotp_exceptions_description', ''),
        ];
    }

    public function webformConfig(): array
    {
        return array_replace(parent::webformConfig(), ['listview' => 'totp-exceptions.php', 'user_hardcoded_field' => 'username']);
    }

    protected function authorized(): bool
    {
        if (! Config::bool('totp')) {
            return false;
        }

        return $this->actor === '' ? $this->localConsole() : $this->activeActor()->exists();
    }

    private function localConsole(): bool
    {
        return $this->actor === '' && PHP_SAPI === 'cli' && defined('POSTFIXADMIN_CLI');
    }

    /** @return list<string> */
    private function managedDomains(): array
    {
        $assignments = $this->database->table('domain_admins')->select('domain')
            ->where('username', $this->actor)->where('active', true)->where('domain', '<>', 'ALL');
        /** @var list<string> $domains */
        $domains = $this->database->table('domain')->where('active', true)->where('backupmx', false)
            ->whereIn('domain', $assignments)->pluck('domain')->all();

        return $domains;
    }

    private function activeActor(): Builder
    {
        return $this->database->table($this->administratorPortal ? 'admin' : 'mailbox')
            ->where('username', $this->actor)->where('active', true);
    }

    private function globalAdmin(): bool
    {
        return $this->administratorPortal !== 0 && $this->actor !== ''
            && $this->activeActor()->where('superadmin', true)->exists();
    }

    protected function scope(): Builder
    {
        $query = $this->database->table(self::TABLE);
        if (! $this->authorized()) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->actor === '' || ($this->listScope['global'] ?? $this->globalAdmin())) {
            return $query;
        }

        return $query->where(function (Builder $scope): void {
            $scope->where('username', $this->actor);
            if (! $this->administratorPortal) {
                $scope->orWhere('username', self::domainOf($this->actor))->orWhereNull('username');

                return;
            }
            if ($this->dedicatedList) {
                $scope->orWhere('username', self::domainOf($this->actor))->orWhereNull('username');
            }
            $domains = $this->listScope['domains'] ?? $this->managedDomains();
            if ($domains !== []) {
                $scope->orWhereIn('username', $domains);
            }
            foreach ($domains as $domain) {
                $suffix = strtr($domain, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $scope->orWhereRaw("username LIKE ? ESCAPE '!'", ['%@'.$suffix]);
            }
        });
    }

    public function mayTarget(?string $target): bool
    {
        if ($this->actor === '' || ($this->listScope === null && ! $this->authorized())) {
            return false;
        }
        if (! $this->administratorPortal) {
            return $target === $this->actor;
        }

        return ($this->listScope['global'] ?? $this->globalAdmin())
            || ($target !== null && in_array(self::domainOf($target), $this->listScope['domains'] ?? $this->managedDomains(), true));
    }

    protected function prepareInput(array $input): void
    {
        $password = $input['password_current'] ?? '';
        $table = $this->administratorPortal ? 'admin' : 'mailbox';
        if ($this->actor === '' || ! is_string($password) || $password === ''
            || ! (new Login($table))->login($this->actor, $password)) {
            $this->errormsg['password_current'] = Config::lang('pPassword_password_current_text_error');
        }
    }

    protected function validateScope(array &$values): void
    {
        $stored = $this->result();
        $rawTarget = array_key_exists('username', $values) ? $values['username'] : ($stored['username'] ?? null);
        $this->target = $this->administratorPortal ? (is_string($rawTarget) && $rawTarget !== '' ? $rawTarget : null) : $this->actor;
        if (! $this->mayTarget($this->target)) {
            $this->errormsg['username'] = Config::lang($this->target === null ? 'pException_user_global_error' : 'pException_user_entire_domain_error');
        }
        if ($this->target !== null && mb_strlen($this->target) > 255) {
            $this->errormsg['username'] = Config::lang_f('invalid_value_given', 'username');
        }
        if ($this->new || array_key_exists('username', $values) || ! $this->administratorPortal) {
            $values['username'] = $this->target;
        }

        $ip = $values['ip'] ?? $stored['ip'] ?? '';
        $this->ip = is_string($ip) ? $ip : '';
        if (! filter_var($this->ip, FILTER_VALIDATE_IP)) {
            $this->errormsg['ip'] = Config::lang($this->ip === '' ? 'pException_ip_empty_error' : 'pException_ip_error');
        }
        $description = $values['description'] ?? $stored['description'] ?? '';
        if ($this->new || array_key_exists('description', $values)) {
            if (! is_string($description) || trim($description) === '') {
                $this->errormsg['description'] = Config::lang('pException_desc_empty_error');
            } elseif (mb_strlen($description) > 255) {
                $this->errormsg['description'] = Config::lang_f('invalid_value_given', 'description');
            }
        }
        unset($values['password_current']);
    }

    /**
     * The dedicated screen replaces a matching exception, as its existing form does.
     *
     * @param  array<string, mixed>  $input
     */
    public function replace(array $input): bool
    {
        $this->dedicated = true;
        try {
            return $this->init('') && $this->set($input) && $this->save();
        } finally {
            $this->dedicated = false;
        }
    }

    protected function beforeSave(array &$values): bool
    {
        if ($this->activeActor()->lockForUpdate()->first(['username']) === null || ! $this->mayTarget($this->target)) {
            return false;
        }
        if ($this->new && $this->dedicated) {
            $this->scope()->where('username', $this->target)->where('ip', $this->ip)->delete();
        }

        return true;
    }

    public function save(): bool
    {
        if (! parent::save()) {
            return false;
        }

        return ! $this->new || $this->runScript('add', $this->dedicated ? $this->actor : ($this->target ?? ''), $this->ip);
    }

    public function delete(): bool
    {
        if (! parent::delete()) {
            return false;
        }

        $row = $this->result();

        $target = is_string($row['username'] ?? null) ? $row['username'] : '';
        $ip = is_string($row['ip'] ?? null) ? $row['ip'] : '';

        return $this->runScript('delete', $this->dedicated ? $this->actor : $target, $ip);
    }

    public function revoke(): bool
    {
        $this->dedicated = true;
        try {
            return $this->delete();
        } finally {
            $this->dedicated = false;
        }
    }

    public function listDedicated(): void
    {
        $this->dedicatedList = true;
        try {
            $this->getList([]);
        } finally {
            $this->dedicatedList = false;
        }
    }

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     */
    public function getList(array $search, array $modes = [], int $limit = -1, int $offset = -1): bool
    {
        $global = $this->globalAdmin();
        $this->listScope = ['global' => $global, 'domains' => $global || ! $this->administratorPortal ? [] : $this->managedDomains()];
        try {
            return parent::getList($search, $modes, $limit, $offset);
        } finally {
            $this->listScope = null;
        }
    }

    protected function displayRow(array $row, array $dates): array
    {
        $row = parent::displayRow($row, $dates);
        $target = is_string($row['username'] ?? null) ? $row['username'] : null;
        $row['_can_edit'] = (int) (! empty($row['_can_edit']) && $this->mayTarget($target));
        $row['_can_delete'] = (int) (! empty($row['_can_delete']) && ($this->localConsole() || ($this->actor !== '' && ($target === $this->actor || $this->mayTarget($target)))));

        return $row;
    }

    protected function deleteAudit(array $row): array
    {
        return [$this->actor, is_string($row['ip'] ?? null) ? $row['ip'] : ''];
    }

    private function runScript(string $action, string $target, string $ip): bool
    {
        $command = Config::read_string('mailbox_post_totp_exception_'.$action.'_script');
        if ($command === '') {
            return true;
        }
        try {
            if (Exec::run($command.' '.escapeshellarg($target).' '.escapeshellarg($ip).' 2>&1')->retval === 0) {
                return true;
            }
        } catch (RuntimeException) {
            // The database change has already committed. Report the hook warning.
        }
        $this->errormsg[] = Config::lang('mailbox_post_totp_exception_'.$action.'_failed');

        return false;
    }

    private static function domainOf(string $target): string
    {
        $separator = strrpos($target, '@');

        return $separator === false ? $target : substr($target, $separator + 1);
    }
}
