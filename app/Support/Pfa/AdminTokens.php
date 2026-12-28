<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;
use App\Support\PostfixAdmin;
use App\Support\PostfixAdminDatabase;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final readonly class AdminTokens
{
    public const MAX_DAYS = 90;

    /** The caller must establish the signed-in administrator's identity. */
    public function __construct(private string $username) {}

    public static function pruneIfDue(): bool
    {
        if (! Config::bool('api_enabled')) {
            return true;
        }

        $minutes = MaintenanceSchedule::interval('api_cleanup', 60);
        $key = 'pfa-api:cleanup:'.$minutes;
        try {
            if (Cache::has($key)) {
                return true;
            }

            Cache::lock('pfa-api-prune', 3600)->get(static function () use ($key, $minutes): void {
                if (Cache::has($key) || app(PostfixAdmin::class)->loadedSchemaRevision() < 1862) {
                    return;
                }

                AdminAccessToken::expiredQuery()->delete();
                Cache::put($key, true, now()->startOfMinute()->addMinutes($minutes));
            });

            return true;
        } catch (\Throwable $error) {
            // Maintenance must never interrupt authentication or expose SQL details.
            Log::warning('API token cleanup failed', ['exception_type' => $error::class]);

            return false;
        }
    }

    /** Only trusted account operations may pass a target other than the signed-in actor. */
    public static function revokeAll(PostfixAdminDatabase $database, string $username): void
    {
        if (check_db_version(false) >= 1861) {
            $database->table('admin_api_tokens')->where('tokenable_id', $username)->delete();
        }
    }

    public static function passwordChanged(PostfixAdminDatabase $database, string $username): void
    {
        if (Config::bool('api_revoke_on_password_change')) {
            self::revokeAll($database, $username);
        }
    }

    public function revokeMine(): void
    {
        $db = new PostfixAdminDatabase;
        $db->connection()->transaction(function () use ($db): void {
            $account = $db->table('admin')->where('username', $this->username)->where('active', true);
            if ($account->lockForUpdate()->first(['username']) === null) {
                throw new ModelNotFoundException;
            }
            self::revokeAll($db, $this->username);
        });
    }

    /** A notification failure must not hide an already issued key. */
    public function notifyIssuance(bool $renewed, string $ip): void
    {
        try {
            if (filter_var($this->username, FILTER_VALIDATE_EMAIL) !== false) {
                $subject = Config::lang('pMenu_api_tokens');
                $body = $subject.' — '.Config::lang($renewed ? 'api_renew' : 'api_create')."\nIP: ".$ip."\n".now()->toIso8601String();
                if (smtp_mail($this->username, smtp_get_admin_email(false), $subject, $body)) {
                    return;
                }
            }
        } catch (\Throwable) {
            // SMTP exceptions can contain sensitive transport details.
        }
        ApiSecurity::audit('token.notification', $ip, 502, $this->username);
    }

    public function requiresTotp(): bool
    {
        return Config::bool('api_require_totp') || (new TotpPf('admin', new Login('admin')))->usesTOTP($this->username);
    }

    private function confirm(#[\SensitiveParameter] string $code): void
    {
        $totp = new TotpPf('admin', new Login('admin'));
        $enrolled = $totp->usesTOTP($this->username);
        if (Config::bool('api_require_totp') && ! $enrolled) {
            throw new DomainException('pMenu_totp');
        }
        if ($enrolled && (! preg_match('/\A[0-9]{6}\z/', $code)
            || ! $totp->checkUserTOTP($this->username, $code))) {
            throw new DomainException('pTOTP_confirm');
        }
    }

    /** @return list<string> */
    public function available(): array
    {
        return AdminApiAccess::available(new DomainScope($this->username));
    }

    private function owner(bool $lock = false): ApiAdmin
    {
        $query = ApiAdmin::query()->where('active', true)->whereKey($this->username);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    /** @return Builder<AdminAccessToken> */
    private function activeTokens(ApiAdmin $owner): Builder
    {
        $expired = AdminAccessToken::expiredQuery()->where('tokenable_id', $this->username)->select('id');

        /** @var Builder<AdminAccessToken> $query */
        $query = $owner->tokens()->getQuery();
        $query->whereNotIn('id', $expired);

        return $query;
    }

    /** @return list<AdminAccessToken> */
    public function tokens(): array
    {
        /** @var list<AdminAccessToken> $tokens */
        $tokens = $this->activeTokens($this->owner())->orderByDesc('id')
            ->get(['id', 'tokenable_id', 'name', 'abilities', 'created_at', 'last_used_at', 'expires_at', 'allowed_ips'])->all();

        return $tokens;
    }

    public function revoke(int $id): void
    {
        if ($this->owner()->tokens()->whereKey($id)->delete() !== 1) {
            throw new ModelNotFoundException;
        }
    }

    /** @param array<array-key, mixed> $abilities */
    public function create(string $name, array $abilities, int $days, string $networks, #[\SensitiveParameter] string $code): string
    {
        return (new ApiAdmin)->getConnection()->transaction(function () use ($name, $abilities, $days, $networks, $code): string {
            $owner = $this->owner(true);
            $this->confirm($code);

            return $this->issue($owner, trim($name), $abilities, $days, ApiSecurity::networks($networks));
        });
    }

    public function renew(int $id, int $days, #[\SensitiveParameter] string $code): string
    {
        return (new ApiAdmin)->getConnection()->transaction(function () use ($id, $days, $code): string {
            $owner = $this->owner(true);
            /** @var AdminAccessToken $previous */
            $previous = $owner->tokens()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (AdminAccessToken::expiredQuery()->whereKey($id)->exists()) {
                throw new ModelNotFoundException;
            }
            $this->confirm($code);
            $abilities = array_values(array_filter($this->available(), static fn (string $ability): bool => $previous->can($ability)));
            $previous->delete();

            return $this->issue($owner, $previous->name, $abilities, $days, $previous->allowed_ips);
        });
    }

    /** @param array<array-key, mixed> $abilities */
    private function issue(ApiAdmin $owner, string $name, array $abilities, int $days, ?string $networks): string
    {
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('name');
        }
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new DomainException('reply_days');
        }
        $allowed = $this->available();
        if ($abilities === [] || ! array_is_list($abilities)) {
            throw new DomainException('api_permissions');
        }
        $selected = [];
        foreach ($abilities as $ability) {
            if (! is_string($ability) || ! in_array($ability, $allowed, true)) {
                throw new DomainException('api_permissions');
            }
            $selected[$ability] = $ability;
        }

        if ($this->activeTokens($owner)->count() >= ApiSecurity::limit('api_max_tokens')) {
            throw new DomainException('api_token_limit');
        }
        $issued = $owner->createToken($name, array_values($selected), now()->addDays($days));
        if ($networks !== null) {
            $issued->accessToken->forceFill(['allowed_ips' => $networks])->saveOrFail();
        }

        return $issued->plainTextToken;
    }
}
