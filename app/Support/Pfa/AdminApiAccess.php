<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;

final readonly class AdminApiAccess
{
    private const SCOPED = [
        'domains:read',
        'domain-aliases:read', 'domain-aliases:create', 'domain-aliases:update', 'domain-aliases:delete',
        'mailboxes:read', 'mailboxes:create', 'mailboxes:update', 'mailboxes:delete',
        'aliases:read', 'aliases:create', 'aliases:update', 'aliases:delete',
        'vacation:read', 'vacation:create', 'vacation:update', 'vacation:delete',
        'fetchmail:read', 'fetchmail:create', 'fetchmail:update', 'fetchmail:delete',
        'quotas:read', 'logs:read',
    ];

    private const GLOBAL_ONLY = [
        'domains:create', 'domains:update', 'domains:delete',
        'admins:read', 'admins:create', 'admins:update', 'admins:delete',
    ];

    private DomainScope $scope;

    /** Build for the authenticated Sanctum identity on each request. */
    public function __construct(private ApiAdmin $admin)
    {
        $username = $admin->getKey();
        $this->scope = new DomainScope(is_string($username) ? $username : '');
    }

    public function actor(): string
    {
        $key = $this->admin->getKey();

        return is_string($key) ? $key : '';
    }

    /** @return list<string> */
    public static function available(DomainScope $scope): array
    {
        if (! $scope->active()) {
            return [];
        }

        return $scope->global() ? [...self::SCOPED, ...self::GLOBAL_ONLY] : self::SCOPED;
    }

    /** @return list<string> */
    public function abilities(): array
    {
        $token = $this->admin->currentAccessToken();
        if (! $token instanceof AdminAccessToken || $token->tokenable_id !== $this->admin->getKey()
            || $token->tokenable_type !== ApiAdmin::class) {
            return [];
        }

        $available = self::available($this->scope);

        return array_values(array_filter($available, static fn (string $ability): bool => $token->can($ability)));
    }

    /** @return list<string> */
    public function domains(string $ability): array
    {
        if (! in_array($ability, $this->abilities(), true)) {
            return [];
        }

        /** @var list<string> $names */
        $names = $this->scope->domains()->orderBy('domain')->pluck('domain')->all();

        return $names;
    }

    /** A domain is mandatory for scoped operations, even for global administrators. */
    public function allows(string $ability, ?string $domain = null): bool
    {
        if (! in_array($ability, $this->abilities(), true)) {
            return false;
        }
        if ($domain === null) {
            return in_array($ability, self::GLOBAL_ONLY, true);
        }

        return $domain !== '' && $this->scope->domains()->where('domain', $domain)->exists();
    }
}
