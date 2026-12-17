<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Database\QueryException;

abstract class AutoNumberedAccount extends AccountRecord
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<array-key, string>  $errors
     *
     * @param-out array<array-key, string> $errors
     */
    abstract protected function validateOperation(array &$values, array &$errors): void;

    protected function prepareWrite(int|string|null $id, array $values): ?array
    {
        return $values;
    }

    protected function beforeDelete(int|string $id): void {}

    protected function afterDelete(int|string $id): void {}

    /** @param array<string, mixed> $values */
    protected function saveAuditDomain(array $values): string
    {
        return '';
    }

    /** @param array<string, mixed> $row
     * @return array{string, string}
     */
    abstract protected function deleteAudit(array $row): array;

    public function find(string $name): ?array
    {
        $id = $this->initialId($name);

        return $id === null || ! $this->mayAccess() ? null : $this->findRecord($id);
    }

    public function search(array $search = [], array $modes = [], int $limit = -1, int $offset = -1): array
    {
        return $this->mayAccess() ? $this->records($search, $modes, $limit, $offset) : [];
    }

    public function pages(array $search, array $modes): array
    {
        return $this->mayAccess() ? $this->recordPages($search, $modes) : [];
    }

    public function create(string $name, array $input): array
    {
        if (! $this->new || ! $this->mayAccess()) {
            return $this->failure([Config::lang(static::SAVE_ERROR)]);
        }
        if ($name !== '') {
            $message = $this->find($name) === null
                ? 'auto_increment value, you must pass an empty string!'
                : Config::lang(static::ALREADY_EXISTS);

            return $this->failure(['id' => $message]);
        }

        return $this->write(null, $input);
    }

    public function update(string $name, array $input): array
    {
        $id = $this->initialId($name);
        if ($this->new || $id === null || ! $this->mayAccess()) {
            return $this->failure(['id' => $this->notFoundMessage()]);
        }

        return $this->write($id, $input);
    }

    /** @param array<string, mixed> $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>}
     */
    private function write(int|string|null $id, array $input): array
    {
        $errors = [];
        $values = $this->validateFields($input, $errors);
        $this->validateOperation($values, $errors);
        if ($errors !== []) {
            return $this->failure($errors);
        }

        $db = $this->database->connection();
        try {
            $saved = $db->transaction(function () use ($id, $values, $db): bool {
                if (! $this->mayAccess()) {
                    return false;
                }

                if ($id !== null && $this->lockedRecord($id, '_can_edit') === null) {
                    return false;
                }
                $values = $this->prepareWrite($id, $values);
                if ($values === null) {
                    return false;
                }
                $timestamp = $db->raw('CURRENT_TIMESTAMP');
                if ($id === null) {
                    return $this->database->table(static::TABLE)->insert(array_replace($values, ['created' => $timestamp, 'modified' => $timestamp]));
                }

                $this->scope()->where('id', $id)->update(array_replace($values, ['modified' => $timestamp]));

                return true;
            }, 3);
        } catch (QueryException $error) {
            error_log(static::MODULE.' database operation failed. SQLSTATE: '.$error->getCode());
            $saved = false;
        }
        if (! $saved) {
            return $this->failure([Config::lang(static::SAVE_ERROR)]);
        }

        db_log($this->saveAuditDomain($values), $id === null ? static::CREATE_ACTION : static::EDIT_ACTION, (string) $id, $this->actor !== '' ? $this->actor : null);

        return ['saved' => true, 'errors' => [], 'messages' => ['success' => Config::lang(static::SAVE_SUCCESS)]];
    }

    public function remove(string $name): array
    {
        $id = $this->initialId($name);
        if ($id === null || ! $this->mayAccess()) {
            return $this->failure(['id' => $this->notFoundMessage()]);
        }
        try {
            $deleted = $this->database->connection()->transaction(function () use ($id): ?array {
                $row = $this->mayAccess() ? $this->lockedRecord($id, '_can_delete') : null;
                if ($row === null) {
                    return null;
                }
                $this->beforeDelete($id);
                if ($this->scope()->where('id', $id)->delete() !== 1) {
                    return null;
                }
                $this->afterDelete($id);

                return $row;
            }, 3);
        } catch (QueryException $error) {
            error_log(static::MODULE.' database operation failed. SQLSTATE: '.$error->getCode());

            return $this->failure([Config::lang(static::SAVE_ERROR)]);
        }
        if ($deleted === null) {
            return $this->failure([$this->notFoundMessage()]);
        }
        [$domain, $data] = $this->deleteAudit($deleted);
        db_log($domain, static::DELETE_ACTION, $data, $this->actor !== '' ? $this->actor : null);
        $label = $deleted[static::LABEL_FIELD] ?? $id;
        $label = $this->removalLabel($deleted, is_scalar($label) ? (string) $label : (string) $id);

        return ['saved' => true, 'errors' => [], 'messages' => [Config::lang_f('pDelete_delete_success', $label)]];
    }

    /** @param array<string, mixed> $row */
    protected function removalLabel(array $row, string $fallback): string
    {
        return $fallback;
    }

    /** @return array<string, mixed>|null */
    private function lockedRecord(int|string $id, string $permission): ?array
    {
        if ($this->scope()->where('id', $id)->lockForUpdate()->first(['id']) === null) {
            return null;
        }
        $row = $this->findRecord($id);

        return empty($row[$permission]) ? null : $row;
    }

    protected function mayAccess(): bool
    {
        if (! $this->administratorPortal) {
            return false;
        }
        if ($this->actor === '') {
            return true;
        }
        $admin = $this->database->table('admin')->where('username', $this->actor)->where('active', true);
        if (static::GLOBAL_ROLE_SETTING !== null && ! Config::bool(static::GLOBAL_ROLE_SETTING)) {
            $admin->where('superadmin', true);
        }

        return $admin->exists();
    }

    /** @param array<array-key, string> $errors
     * @return array{saved: false, errors: array<array-key, string>, messages: array{}}
     */
    private function failure(array $errors): array
    {
        return ['saved' => false, 'errors' => $errors, 'messages' => []];
    }
}
