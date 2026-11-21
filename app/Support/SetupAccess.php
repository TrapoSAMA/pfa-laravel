<?php

declare(strict_types=1);

namespace App\Support;

use Config;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class SetupAccess
{
    public function configured(): bool
    {
        $hash = Config::read('setup_password');

        return is_string($hash) && password_get_info($hash)['algo'] !== null;
    }

    public function authorize(Request $request): void
    {
        $key = 'pfa-setup:'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429);

        $password = $request->input('setup_password');
        $hash = Config::read('setup_password');
        if (! $this->configured() || ! is_string($password) || ! password_verify($password, $hash)) {
            RateLimiter::hit($key, 60);
            abort(403);
        }
        RateLimiter::clear($key);
    }
}
