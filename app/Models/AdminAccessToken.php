<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\PostfixAdmin;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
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

    public static function findToken(#[\SensitiveParameter] $token): ?static
    {
        $record = parent::findToken($token);
        if ($record === null || $record->tokenable_type !== ApiAdmin::class) {
            return null;
        }

        $admin = app(PostfixAdmin::class)->activeAdmin($record->tokenable_id);
        if ($admin === null || $admin['username'] !== $record->tokenable_id) {
            return null;
        }

        return $record->setRelation('tokenable', (new ApiAdmin)->newFromBuilder($admin));
    }
}
