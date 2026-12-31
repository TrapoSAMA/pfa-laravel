<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\DomainAliases;
use App\Support\PostfixAdmin;
use App\Support\PostfixAdminDatabase;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use OutOfBoundsException;
use SensitiveParameter;

final readonly class ApiResources
{
    public const ACCOUNTS = [
        'domains' => Domain::class, 'admins' => Admin::class, 'mailboxes' => Mailbox::class,
        'aliases' => Alias::class, 'fetchmail' => Fetchmail::class, 'quotas' => Mailbox::class,
    ];

    private const IDS = [
        'domains' => 'domain', 'admins' => 'username', 'mailboxes' => 'username',
        'aliases' => 'address', 'domain-aliases' => 'alias_domain', 'vacation' => 'email',
    ];

    private const READ = [
        'domains' => ['domain', 'description', 'aliases', 'mailboxes', 'maxquota', 'quota', 'transport', 'backupmx', 'active'],
        'admins' => ['username', 'superadmin', 'domains', 'active'],
        'mailboxes' => ['username', 'domain', 'name', 'active', 'smtp_active'],
        'quotas' => ['username', 'domain', 'quota', 'quotabytes'],
        'aliases' => ['address', 'domain', 'description', 'goto', 'goto_mailbox', 'active'],
        'domain-aliases' => ['alias_domain', 'target_domain', 'active'],
        'fetchmail' => ['id', 'domain', 'mailbox', 'src_server', 'src_port', 'src_user', 'src_folder', 'src_auth', 'protocol', 'keep', 'poll_time', 'fetchall', 'usessl', 'sslcertck', 'active'],
    ];

    private const WRITE = [
        'domains' => ['description', 'aliases', 'mailboxes', 'maxquota', 'quota', 'transport', 'backupmx', 'active', 'default_aliases', 'password_expiry'],
        'admins' => ['password', 'domains', 'superadmin', 'active'],
        'mailboxes' => ['name', 'password', 'quota', 'active', 'smtp_active', 'welcome_mail'],
        'aliases' => ['description', 'goto', 'goto_mailbox', 'active'],
        'domain-aliases' => ['target_domain', 'active'],
        'fetchmail' => ['mailbox', 'src_server', 'src_port', 'src_user', 'src_password', 'src_folder', 'src_auth', 'protocol', 'keep', 'poll_time', 'fetchall', 'usessl', 'sslcertck', 'active'],
        'vacation' => ['subject', 'body', 'interval_time', 'activeFrom', 'activeUntil'],
    ];

    public function __construct(
        private PostfixAdmin $backend,
        private PostfixAdminDatabase $database,
        private DomainAliases $aliases,
        private Vacation $vacation,
    ) {}

    /**
     * The access object must come from the authenticated administrator.
     *
     * @param  array<string,mixed>  $input
     * @return array<array-key,mixed>
     */
    public function execute(AdminApiAccess $access, string $resource, string $operation, ?string $id, #[SensitiveParameter] array $input, int $limit = 25, int $offset = 0): array
    {
        if (! isset(self::ACCOUNTS[$resource]) && ! in_array($resource, ['domain-aliases', 'vacation', 'logs'], true)) {
            throw new OutOfBoundsException;
        }
        $ability = $resource.':'.$operation;
        if (! in_array($ability, $access->abilities(), true)) {
            throw new AuthorizationException;
        }
        $feature = ['fetchmail' => 'fetchmail', 'domain-aliases' => 'alias_domain', 'vacation' => 'vacation', 'logs' => 'logging', 'quotas' => 'quota'][$resource] ?? null;
        if ($feature !== null && ! Config::bool($feature)) {
            throw new AuthorizationException;
        }
        if ($limit < 1 || $limit > 100 || $offset < 0 || $offset > 1000000) {
            throw new InvalidArgumentException('Invalid pagination.');
        }
        if ($operation === 'create' && isset(self::IDS[$resource])) {
            $field = self::IDS[$resource];
            $id = is_string($input[$field] ?? null) ? $input[$field] : '';
            unset($input[$field]);
        }
        if (($id !== null && (trim($id) === '' || strlen($id) > 255 || preg_match('/[\x00-\x1f]/', $id)))
            || ($id === null && in_array($operation, ['update', 'delete'], true))) {
            throw new InvalidArgumentException('Invalid identifier.');
        }
        if ($operation === 'create' || $operation === 'update') {
            $this->validateInput($resource, $input, $operation);
        }
        $actor = $access->actor();
        $roles = (new DomainScope($actor))->global() ? ['admin', 'global-admin'] : ['admin'];
        $this->backend->labels('en');

        /** @var array<array-key,mixed> */
        return $this->backend->asActor($actor, $roles, function () use ($resource, $operation, $actor, $access, $ability, $input, $id, $limit, $offset): array {
            if ($resource === 'logs') {
                $query = $this->database->table('log');
                if (! (new DomainScope($actor))->global()) {
                    $query->whereIn('domain', $access->domains($ability));
                }

                return $query->orderByDesc('timestamp')->orderBy('username')->offset($offset)->limit($limit)
                    ->get(['timestamp', 'username', 'domain', 'action', 'data'])->all();
            }
            if ($resource === 'domain-aliases') {
                return $this->domainAliases($access->domains($ability), $operation, $id, $input, $limit, $offset);
            }
            if ($resource === 'vacation') {
                return $this->vacations($access, $operation, $id, $input, $limit, $offset);
            }
            $class = $resource === 'aliases' && $id !== null && in_array($operation, ['read', 'update'], true)
                && MailboxForwarding::isMailbox($id) ? MailboxForwarding::class : self::ACCOUNTS[$resource];
            $handler = new $class((int) ($operation === 'create'), $actor, activeAssignmentsOnly: true);
            if ($handler instanceof Mailbox && $resource === 'mailboxes'
                && ($operation === 'delete' || ($operation === 'read' && isset($input['preview'])))) {
                return $this->mailboxRemoval($handler, $access, $id, $operation, $input);
            }
            if ($operation === 'read') {
                if ($id === null) {
                    return array_values(array_map(fn (array $row): array => $this->project($resource, $row), $handler->search([], [], $limit, $offset)));
                }

                return $this->project($resource, $handler->find($id) ?? throw new OutOfBoundsException);
            }
            if ($operation !== 'create' && $handler->find((string) $id) === null) {
                throw new OutOfBoundsException;
            }
            $fields = $handler->getStruct();
            foreach (array_keys($input) as $key) {
                if (empty($fields[$key]['editable'])) {
                    throw new InvalidArgumentException('Field is not editable.');
                }
            }
            if (isset($input['password'])) {
                $input['password2'] = $input['password'];
            }
            $result = match ($operation) {
                'create' => $handler->create($id ?? '', $input),
                'update' => $handler->update((string) $id, $input),
                'delete' => $handler->remove((string) $id),
                default => throw new InvalidArgumentException,
            };
            if (! $result['saved']) {
                throw new InvalidArgumentException('The handler rejected the operation.');
            }

            return $result['errors'] === [] ? ['saved' => true] : ['saved' => true, 'warnings' => true];
        });
    }

    private function mailboxRemoval(Mailbox $handler, AdminApiAccess $access, ?string $id, string $operation, array $input): array
    {
        $abilities = $access->abilities();
        if (! in_array('mailboxes:delete', $abilities, true)) {
            throw new AuthorizationException;
        }
        if ($id === null) {
            throw new InvalidArgumentException;
        }
        $preview = $handler->removalPreview($id, $abilities) ?? throw new OutOfBoundsException;
        if ($operation === 'read') {
            if ($input['preview'] !== 'delete') {
                throw new InvalidArgumentException;
            }

            $preview['routes'] = (object) $preview['routes'];

            return $preview;
        }

        $keep = $input['keep'] ?? [];
        $cleanup = array_key_exists('cleanup', $input) ? $input['cleanup'] : 'true';
        if (array_diff(array_keys($input), ['cleanup', 'keep', 'revision'])
            || ! in_array($cleanup, ['true', 'false'], true)
            || ! is_array($keep) || ! array_is_list($keep)
            || (array_key_exists('keep', $input) && ($keep === [] || $cleanup === 'false' || ! isset($input['revision'])))
            || (array_key_exists('revision', $input) && $input['revision'] !== $preview['revision'])) {
            throw new InvalidArgumentException;
        }
        $selected = $cleanup === 'false' ? [] : RouteIntegrity::except($preview['routes'], $keep);
        $result = $handler->remove($id, $selected, $preview['revision'], $abilities);
        if (! $result['saved']) {
            throw new InvalidArgumentException;
        }

        return $result['errors'] === [] ? ['saved' => true] : ['saved' => true, 'warnings' => true];
    }

    /** @param array<string,mixed> $input */
    private function validateInput(string $resource, #[SensitiveParameter] array $input, string $operation): void
    {
        if (($operation === 'update' && $input === []) || array_diff(array_keys($input), self::WRITE[$resource])) {
            throw new InvalidArgumentException('Unknown or missing fields.');
        }
        if (in_array($resource, ['admins', 'mailboxes'], true) && ($operation === 'create' || isset($input['password'])) && ($input['password'] ?? '') === '') {
            throw new InvalidArgumentException('Password required.');
        }
        foreach ($input as $key => $value) {
            if (in_array($key, ['domains', 'goto'], true)) {
                if (! is_array($value) || ! array_is_list($value) || array_filter($value, 'is_string') !== $value) {
                    throw new InvalidArgumentException('Expected a list of strings.');
                }
            } elseif (! is_string($value) && ! is_int($value) && ! is_bool($value)) {
                throw new InvalidArgumentException('Expected a scalar value.');
            } elseif (in_array($key, ['password', 'src_password', 'subject', 'body', 'target_domain', 'mailbox', 'activeFrom', 'activeUntil', 'src_server', 'src_user', 'src_folder', 'protocol', 'src_auth', 'description', 'name', 'transport'], true) && ! is_string($value)) {
                throw new InvalidArgumentException('Expected a string.');
            }
        }
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function project(string $resource, array $row): array
    {
        return array_intersect_key($row, array_flip(self::READ[$resource]));
    }

    /** @param list<string> $domains
     * @param  array<string,mixed>  $input
     * @return array<array-key,mixed>
     */
    private function domainAliases(array $domains, string $operation, ?string $id, array $input, int $limit, int $offset): array
    {
        if ($id === null) {
            $query = $this->aliases->filteredList($domains, [], [])->whereIn('target_domain', $domains)->offset($offset)->limit($limit);

            return array_values(array_map(fn (array $row): array => $this->project('domain-aliases', $row), $this->aliases->listRows($query)));
        }
        if (! in_array($id, $domains, true)) {
            throw new OutOfBoundsException;
        }
        $current = $this->aliases->find($domains, $id);
        if ($operation !== 'create' && ! in_array($current['target_domain'] ?? null, $domains, true)) {
            throw new OutOfBoundsException;
        }
        if ($operation === 'read') {
            return $this->project('domain-aliases', $current ?? throw new OutOfBoundsException);
        }
        if (isset($input['target_domain']) && ! in_array($input['target_domain'], $domains, true)) {
            throw new AuthorizationException;
        }
        if ($operation === 'create') {
            $input['alias_domain'] = $id;
        }
        $values = [];
        foreach ($input as $key => $value) {
            if (! is_scalar($value)) {
                throw new InvalidArgumentException;
            }
            $values[$key] = is_bool($value) ? (int) $value : (string) $value;
        }
        [, $errors] = $operation === 'delete'
            ? $this->aliases->delete($domains, $id)
            : $this->aliases->save($domains, $operation === 'create' ? null : $id, $values);
        if ($errors !== []) {
            throw new InvalidArgumentException('Invalid domain alias.');
        }

        return ['saved' => true];
    }

    /** @param array<string,mixed> $input
     * @return array<array-key,mixed>
     */
    private function vacations(AdminApiAccess $access, string $operation, ?string $id, array $input, int $limit, int $offset): array
    {
        $actor = $access->actor();
        $ability = 'vacation:'.$operation;
        if (! Config::bool('vacation_control_admin')) {
            throw new AuthorizationException;
        }
        if ($id === null) {
            return $this->database->table('vacation')->whereIn('domain', $access->domains($ability))->where('active', true)
                ->orderBy('email')->offset($offset)->limit($limit)->get(['email', 'domain', 'interval_time', 'activefrom', 'activeuntil'])->all();
        }
        $domain = explode('@', $id, 2)[1] ?? '';
        if (! $access->allows($ability, $domain) || ! $this->vacation->allows($actor, $id, true) || ! $this->vacation->mailbox($id)) {
            throw new OutOfBoundsException;
        }
        if ($operation === 'read') {
            return $this->vacation->details($id) ?: throw new OutOfBoundsException;
        }
        if ($operation === 'delete') {
            $saved = $this->vacation->disable($actor, $id, true);
        } else {
            $current = $operation === 'update' ? $this->vacation->details($id) : [];
            $values = $input + ($current ?: []);
            $subject = $values['subject'] ?? null;
            $body = $values['body'] ?? null;
            $interval = filter_var($values['interval_time'] ?? 0, FILTER_VALIDATE_INT);
            if (! is_string($subject) || trim($subject) === '' || ! is_string($body) || trim($body) === '' || $interval === false) {
                throw new InvalidArgumentException('Invalid vacation message or interval.');
            }
            $from = $this->date($values['activeFrom'] ?? null);
            $until = $this->date($values['activeUntil'] ?? null);
            $saved = $this->vacation->enable($actor, $id, true, $subject, $body, $interval, $from, $until, expectActive: $operation === 'update');
        }
        if (! $saved) {
            throw new InvalidArgumentException('Could not change vacation settings.');
        }

        return ['saved' => true];
    }

    private function date(mixed $value): DateTimeImmutable
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value) : false;
        if (! $date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new InvalidArgumentException('Expected Y-m-d H:i:s.');
        }

        return $date;
    }
}
