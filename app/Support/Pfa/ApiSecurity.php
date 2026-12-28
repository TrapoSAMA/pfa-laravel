<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Models\AdminAccessToken;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;

final class ApiSecurity
{
    public static function networks(string $input): ?string
    {
        if (trim($input) === '') {
            return null;
        }
        $entries = array_map('trim', explode(',', $input));
        if (strlen($input) > 2048 || count($entries) > 32) {
            throw new DomainException('pTotp_exceptions_address');
        }
        foreach ($entries as $entry) {
            [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
            if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false || ($prefix !== null
                && (! preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/', $prefix) || (int) $prefix > (str_contains($ip, ':') ? 128 : 32)))) {
                throw new DomainException('pTotp_exceptions_address');
            }
        }

        return implode(',', array_unique($entries));
    }

    public static function permits(?string $networks, string $ip): bool
    {
        return $networks === null || IpUtils::checkIp($ip, explode(',', $networks));
    }

    public static function limit(string $setting, int $minimum = 1): int
    {
        $value = filter_var(Config::read($setting), FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);

        return is_int($value) ? $value : $minimum;
    }

    public static function retryAfter(string $key, string $setting, bool $consume = true): int
    {
        $key = 'pfa-api:'.$key;
        $limit = self::limit($setting);
        if (! RateLimiter::tooManyAttempts($key, $limit) && (! $consume || RateLimiter::increment($key, 60) <= $limit)) {
            return 0;
        }

        return max(1, RateLimiter::availableIn($key));
    }

    private static function ipKey(string $actor, int $id): string
    {
        return 'pfa-api:last-ip:'.hash('sha256', $actor.':'.$id);
    }

    public static function recordAddress(string $actor, int $id, string $ip): void
    {
        $key = self::ipKey($actor, $id);
        if (Cache::get($key) !== $ip) {
            Cache::put($key, $ip, now()->addDays(30));
        }
    }

    /** @param list<AdminAccessToken> $tokens
     * @return array<int, string>
     */
    public static function addresses(array $tokens): array
    {
        if ($tokens === []) {
            return [];
        }
        $keys = [];
        foreach ($tokens as $token) {
            $keys[$token->id] = self::ipKey($token->tokenable_id, $token->id);
        }
        $values = Cache::many(array_values($keys));
        $addresses = [];
        foreach ($keys as $id => $key) {
            if (is_string($values[$key] ?? null)) {
                $addresses[$id] = $values[$key];
            }
        }

        return $addresses;
    }

    public static function audit(string $operation, string $ip, int $status, ?string $actor = null, ?int $id = null): void
    {
        // Bound log writes while a client is already being throttled.
        if ($status === 429 && ! Cache::add('pfa-api:throttled:'.$operation, true, 60)) {
            return;
        }
        Log::channel('api_audit')->info('PFA API', [
            'operation' => $operation, 'ip' => $ip, 'status' => $status,
            'actor' => $actor, 'token_id' => $id,
        ]);
    }
}
