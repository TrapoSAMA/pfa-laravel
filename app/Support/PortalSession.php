<?php

declare(strict_types=1);

namespace App\Support;

final class PortalSession
{
    /**
     * @param  array{username: string, password: string, superadmin?: bool|int|string}  $account
     * @return array{username: string, credential: string, was_superadmin: bool}
     */
    public static function fromAccount(array $account): array
    {
        return [
            'username' => $account['username'],
            'was_superadmin' => (bool) ($account['superadmin'] ?? false),
            'credential' => hash_hmac('sha256', $account['password'], (string) config('app.key')),
        ];
    }

    /** @return array{username: string, credential: string, was_superadmin: bool}|null */
    public static function current(string $portal, mixed $state): ?array
    {
        if (! is_array($state) || ! is_string($state['username'] ?? null) || ! is_string($state['credential'] ?? null)) {
            return null;
        }

        $table = table_by_key($portal);
        $role = $portal === 'admin' ? ', superadmin' : '';
        $account = db_query_one(
            "SELECT username, password$role FROM $table WHERE username = :username AND active = :active",
            ['username' => $state['username'], 'active' => true],
        );

        $current = $account === null ? null : self::fromAccount($account);

        return $current !== null && hash_equals($current['credential'], $state['credential']) ? $current : null;
    }
}
