<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final readonly class AdminTokens
{
    public const MAX_DAYS = 90;

    /** The caller must establish the signed-in administrator's identity. */
    public function __construct(private string $username) {}

    public function requiresTotp(): bool
    {
        return (new TotpPf('admin', new Login('admin')))->usesTOTP($this->username);
    }

    private function confirm(#[\SensitiveParameter] string $code): void
    {
        if ($this->requiresTotp() && (! preg_match('/\A[0-9]{6}\z/', $code)
            || ! (new TotpPf('admin', new Login('admin')))->checkUserTOTP($this->username, $code))) {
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

    /** @return list<AdminAccessToken> */
    public function tokens(): array
    {
        /** @var list<AdminAccessToken> $tokens */
        $tokens = $this->owner()->tokens()->orderByDesc('id')
            ->get(['id', 'name', 'abilities', 'created_at', 'last_used_at', 'expires_at', 'allowed_ips'])->all();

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
            $this->confirm($code);
            $abilities = array_values(array_filter($this->available(), static fn (string $ability): bool => $previous->can($ability)));
            $secret = $this->issue($owner, $previous->name, $abilities, $days, $previous->allowed_ips);
            $previous->delete();

            return $secret;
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

        $issued = $owner->createToken($name, array_values($selected), now()->addDays($days));
        if ($networks !== null) {
            $issued->accessToken->forceFill(['allowed_ips' => $networks])->saveOrFail();
        }

        return $issued->plainTextToken;
    }
}
