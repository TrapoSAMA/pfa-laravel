<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\Config;

/**
 * @phpstan-type State array{username: string, credential: string, was_superadmin: bool, started_at: int}
 * @phpstan-type Account array{username: string, password: string, totp_secret: ?string, superadmin?: bool|int|string}
 */
final class PortalSession
{
    /**
     * @param  Account  $account
     * @return State
     */
    public static function fromAccount(string $portal, #[\SensitiveParameter] array $account): array
    {
        return [
            'username' => $account['username'],
            'was_superadmin' => (bool) ($account['superadmin'] ?? false),
            'credential' => self::credential($portal, $account),
            'started_at' => now()->getTimestamp(),
        ];
    }

    /** @param Account $account */
    private static function credential(string $portal, #[\SensitiveParameter] array $account): string
    {
        $credentials = [$portal, $account['username'], $account['password'], $account['totp_secret'], ! empty($account['totp_secret']) && Config::bool('totp')];

        return hash_hmac('sha256', serialize($credentials), config()->string('app.key'));
    }

    private static function minutes(string $option, int $default): int
    {
        $minutes = filter_var(Config::read($option), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($minutes) ? $minutes : $default;
    }

    /** @return State|null */
    public static function current(string $portal, mixed $state, bool $pending = false): ?array
    {
        if (! is_array($state) || ! is_string($state['username'] ?? null) || ! is_string($state['credential'] ?? null)
            || ! is_int($state['started_at'] ?? null) || ! is_bool($state['was_superadmin'] ?? null)) {
            return null;
        }

        $limit = self::minutes('portal_session_minutes', 720);
        if ($pending) {
            $limit = min($limit, self::minutes('portal_mfa_minutes', 5));
        }
        $age = now()->getTimestamp() - $state['started_at'];
        if ($age < 0 || $age >= $limit * 60) {
            return null;
        }

        $table = table_by_key($portal);
        $role = $portal === 'admin' ? ', superadmin' : '';
        /** @var Account|null $account */
        $account = db_query_one(
            "SELECT username, password, totp_secret$role FROM $table WHERE username = :username AND active = :active",
            ['username' => $state['username'], 'active' => true],
        );
        if ($account === null || ! hash_equals(self::credential($portal, $account), $state['credential'])) {
            return null;
        }

        $global = (bool) ($account['superadmin'] ?? false);
        if ($global && ! $state['was_superadmin']) {
            return null;
        }

        return [
            'username' => $account['username'],
            'credential' => $state['credential'],
            'was_superadmin' => $global,
            'started_at' => $state['started_at'],
        ];
    }
}
