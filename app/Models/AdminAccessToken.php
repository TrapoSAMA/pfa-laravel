<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Pfa\ApiSecurity;
use App\Support\PostfixAdmin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @property Carbon|null $created_at
 * @property Carbon|null $last_used_at
 * @property string|null $allowed_ips
 * @property int $id
 * @property string $name
 * @property string $tokenable_id
 * @property string $tokenable_type
 */
final class AdminAccessToken extends PersonalAccessToken
{
    protected $connection = 'pfa_api';

    public function getTable(): string
    {
        return trim(table_by_key('admin_api_tokens'), chr(96));
    }

    /** @return Builder<static> */
    public static function expiredQuery(): Builder
    {
        $idle = ApiSecurity::limit('api_idle_days', 0);
        $now = now();

        return self::query()->where('tokenable_type', ApiAdmin::class)->where(function ($query) use ($idle, $now): void {
            $query->where('expires_at', '<=', $now)
                ->orWhere('created_at', '<=', $now->copy()->subMinutes(config()->integer('sanctum.expiration')));
            if ($idle > 0) {
                $query->orWhereRaw('COALESCE(last_used_at, created_at) <= ?', [$now->copy()->subDays($idle)]);
            }
        });
    }

    public static function findToken(#[\SensitiveParameter] $token): ?static
    {
        $record = parent::findToken($token);
        if ($record === null || $record->tokenable_type !== ApiAdmin::class) {
            return null;
        }

        $idle = ApiSecurity::limit('api_idle_days', 0);
        if ($idle > 0 && ($record->last_used_at ?? $record->created_at)?->lte(now()->subDays($idle))) {
            return null;
        }

        $admin = app(PostfixAdmin::class)->activeAdmin($record->tokenable_id);
        if ($admin === null || $admin['username'] !== $record->tokenable_id) {
            return null;
        }

        return $record->setRelation('tokenable', (new ApiAdmin)->newFromBuilder($admin));
    }
}
