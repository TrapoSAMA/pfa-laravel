<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use RuntimeException;

final class TotpException extends AccountRecord implements AccountRead, AccountWrite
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
            'password_current' => AccountField::define(1, 1, 0, 'pass', 'pPassword_password_current', '', not_in_db: 1),
            'id' => AccountField::define(0, 0, 1, 'num', 'pFetchmail_field_id', '', dont_write_to_db: 1),
            'username' => AccountField::define($admin, $admin, 1, 'text', 'pTotp_exceptions_user', ''),
            'ip' => AccountField::define(1, 1, 1, 'text', 'pTotp_exceptions_address', ''),
            'description' => AccountField::define(1, 1, 1, 'text', 'pTotp_exceptions_description', ''),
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
        $error = $this->passwordError($input['password_current'] ?? '');
        if ($error !== null) {
            $this->errormsg['password_current'] = $error;
        }
    }

    private function passwordError(mixed $password): ?string
    {
        $table = $this->administratorPortal ? 'admin' : 'mailbox';
        if ($this->actor === '' || ! is_string($password) || $password === ''
            || ! (new Login($table))->login($this->actor, $password)) {
            return Config::lang('pPassword_password_current_text_error');
        }

        return null;
    }

    protected function validateScope(array &$values): void
    {
        [$this->target, $this->ip] = $this->validateException($values, $this->result(), $this->errormsg);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $stored
     * @param  array<array-key, string>  $errors
     *
     * @param-out array<array-key, string> $errors
     *
     * @return array{string|null, string}
     */
    private function validateException(array &$values, array $stored, array &$errors): array
    {
        $rawTarget = array_key_exists('username', $values) ? $values['username'] : ($stored['username'] ?? null);
        $target = $this->administratorPortal ? (is_string($rawTarget) && $rawTarget !== '' ? $rawTarget : null) : $this->actor;
        if (! $this->mayTarget($target)) {
            $errors['username'] = Config::lang($target === null ? 'pException_user_global_error' : 'pException_user_entire_domain_error');
        }
        if ($target !== null && mb_strlen($target) > 255) {
            $errors['username'] = Config::lang_f('invalid_value_given', 'username');
        }
        if ($this->new || array_key_exists('username', $values) || ! $this->administratorPortal) {
            $values['username'] = $target;
        }

        $ip = $values['ip'] ?? $stored['ip'] ?? '';
        $address = is_string($ip) ? $ip : '';
        if (! filter_var($address, FILTER_VALIDATE_IP)) {
            $errors['ip'] = Config::lang($address === '' ? 'pException_ip_empty_error' : 'pException_ip_error');
        }
        $description = $values['description'] ?? $stored['description'] ?? '';
        if ($this->new || array_key_exists('description', $values)) {
            if (! is_string($description) || trim($description) === '') {
                $errors['description'] = Config::lang('pException_desc_empty_error');
            } elseif (mb_strlen($description) > 255) {
                $errors['description'] = Config::lang_f('invalid_value_given', 'description');
            }
        }
        unset($values['password_current']);

        return [$target, $address];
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

    public function find(string $name): ?array
    {
        $id = $this->initialId($name);

        return $id === null ? null : $this->findRecord($id);
    }

    public function search(array $search = [], array $modes = [], int $limit = -1, int $offset = -1): array
    {
        $global = $this->globalAdmin();
        $this->listScope = ['global' => $global, 'domains' => $global || ! $this->administratorPortal ? [] : $this->managedDomains()];
        try {
            return $this->records($search, $modes, $limit, $offset);
        } finally {
            $this->listScope = null;
        }
    }

    public function pages(array $search, array $modes): array
    {
        return $this->recordPages($search, $modes);
    }

    /** @return array<array-key, array<string, mixed>> */
    public function dedicatedRows(): array
    {
        $this->dedicatedList = true;
        try {
            return $this->search();
        } finally {
            $this->dedicatedList = false;
        }
    }

    public function create(string $name, array $input): array
    {
        if (! $this->new || $name !== '') {
            return $this->failure(['id' => 'auto_increment value, you must pass an empty string!']);
        }

        return $this->write(null, $input, false);
    }

    /** @param array<string, mixed> $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>}
     */
    public function replaceException(array $input): array
    {
        return $this->new ? $this->write(null, $input, true) : $this->failure([$this->notFoundMessage()]);
    }

    public function update(string $name, array $input): array
    {
        $id = $this->initialId($name);

        return $this->new || $id === null ? $this->failure(['id' => $this->notFoundMessage()]) : $this->write($id, $input, false);
    }

    /** @param array<string, mixed> $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>}
     */
    private function write(int|string|null $id, array $input, bool $dedicated): array
    {
        if (! $this->authorized()) {
            return $this->failure([$this->notFoundMessage()]);
        }
        $error = $this->passwordError($input['password_current'] ?? '');
        if ($error !== null) {
            return $this->failure(['password_current' => $error]);
        }
        $errors = [];
        $values = $this->validateFields($input, $errors);
        if ($errors !== []) {
            return $this->failure($errors);
        }

        $db = $this->database->connection();
        try {
            $data = $db->transaction(function () use ($id, $values, $dedicated, $db): array {
                if ($this->activeActor()->lockForUpdate()->first(['username']) === null) {
                    return ['errors' => [$this->notFoundMessage()]];
                }
                $stored = [];
                if ($id !== null) {
                    $query = $this->scope()->where('id', $id);
                    $stored = (clone $query)->lockForUpdate()->first(['id']) === null ? [] : ($this->findRecord($id) ?? []);
                    if (empty($stored['_can_edit'])) {
                        return ['errors' => [$this->notFoundMessage()]];
                    }
                }
                $errors = [];
                [$target, $ip] = $this->validateException($values, $stored, $errors);
                if ($errors !== []) {
                    return ['errors' => $errors];
                }
                $now = $db->raw('CURRENT_TIMESTAMP');
                if ($id === null) {
                    if ($dedicated) {
                        $this->scope()->where('username', $target)->where('ip', $ip)->delete();
                    }
                    $this->database->table(self::TABLE)->insert(array_replace($values, ['created' => $now, 'modified' => $now]));
                } else {
                    $this->scope()->where('id', $id)->update(array_replace($values, ['modified' => $now]));
                }

                return ['target' => $target, 'ip' => $ip];
            }, 3);
        } catch (QueryException $exception) {
            error_log('TOTP exception write failed. SQLSTATE: '.$exception->getCode());

            return $this->failure([Config::lang(self::SAVE_ERROR)]);
        }
        if (isset($data['errors'])) {
            return $this->failure($data['errors']);
        }
        db_log('', $id === null ? self::CREATE_ACTION : self::EDIT_ACTION, (string) $id, $this->actor);
        if ($id === null && ($warning = $this->scriptWarning('add', $dedicated ? $this->actor : ($data['target'] ?? ''), $data['ip'])) !== null) {
            return $this->failure([$warning]);
        }

        return ['saved' => true, 'errors' => [], 'messages' => ['success' => Config::lang(self::SAVE_SUCCESS)]];
    }

    public function remove(string $name, bool $dedicated = false): array
    {
        $id = $this->initialId($name);
        if ($id === null) {
            return $this->failure([$this->notFoundMessage()]);
        }
        try {
            $row = $this->database->connection()->transaction(function () use ($id): ?array {
                $query = $this->scope()->where('id', $id);
                if ((clone $query)->lockForUpdate()->first(['id']) === null) {
                    return null;
                }
                $row = $this->findRecord($id);

                return empty($row['_can_delete']) || $query->delete() !== 1 ? null : $row;
            }, 3);
        } catch (QueryException $exception) {
            error_log('TOTP exception removal failed. SQLSTATE: '.$exception->getCode());

            return $this->failure([Config::lang(self::SAVE_ERROR)]);
        }
        if ($row === null) {
            return $this->failure([$this->notFoundMessage()]);
        }
        [$domain, $ip] = $this->deleteAudit($row);
        db_log($domain, self::DELETE_ACTION, $ip, $this->actor !== '' ? $this->actor : null);
        $target = is_string($row['username'] ?? null) ? $row['username'] : '';
        $warning = $this->scriptWarning('delete', $dedicated ? $this->actor : $target, $ip);
        if ($warning !== null) {
            return $this->failure([$warning]);
        }

        return ['saved' => true, 'errors' => [], 'messages' => [Config::lang_f('pDelete_delete_success', $ip)]];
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
        $warning = $this->scriptWarning($action, $target, $ip);
        if ($warning !== null) {
            $this->errormsg[] = $warning;
        }

        return $warning === null;
    }

    private function scriptWarning(string $action, string $target, string $ip): ?string
    {
        $command = Config::read_string('mailbox_post_totp_exception_'.$action.'_script');
        if ($command === '') {
            return null;
        }
        try {
            if (Exec::run($command.' '.escapeshellarg($target).' '.escapeshellarg($ip).' 2>&1')->retval === 0) {
                return null;
            }
        } catch (RuntimeException) {
            // The database change has already committed. Report the hook warning.
        }

        return Config::lang('mailbox_post_totp_exception_'.$action.'_failed');
    }

    private static function domainOf(string $target): string
    {
        $separator = strrpos($target, '@');

        return $separator === false ? $target : substr($target, $separator + 1);
    }
}
