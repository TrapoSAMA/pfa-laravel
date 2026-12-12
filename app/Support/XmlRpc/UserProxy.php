<?php

declare(strict_types=1);

namespace App\Support\XmlRpc;

// Derived from Postfix Admin public/xmlrpc.php, GPL-2.0-or-later.

use App\Support\Pfa\Login;
use Illuminate\Support\Facades\RateLimiter;

final class UserProxy
{
    public function __construct(private readonly string $username, private readonly string $ip) {}

    /**
     * @param string $old_password
     * @param string $new_password
     * @return boolean true on success
     */
    public function changePassword(string $old_password, string $new_password): bool
    {
        $username = $this->username;

        if (empty($username)) {
            throw new \Exception("not logged in? invalid session");
        }

        return $this->withPasswordLimit(fn (): bool => (new Login('mailbox'))->changePassword($username, $new_password, $old_password));
    }

    /**
     * @param string $username
     * @param string $password
     * @return boolean true if successful.
     */
    public function login(string $username, string $password): bool
    {
        return $username === $this->username
            && $this->withPasswordLimit(fn (): bool => (new Login('mailbox'))->login($this->username, $password));
    }

    private function withPasswordLimit(callable $operation): bool
    {
        $originKey = 'pfa-xmlrpc-password-origin:'.$this->ip;
        $accountKey = 'pfa-xmlrpc-password-account:'.hash('sha256', $this->username);
        if (RateLimiter::tooManyAttempts($originKey, 10) || RateLimiter::tooManyAttempts($accountKey, 10)) {
            return false;
        }

        try {
            if ($operation()) {
                return true;
            }
        } catch (\Exception) {
            // Keep RPC responses independent of internal errors.
        }

        RateLimiter::hit($originKey, 60);
        RateLimiter::hit($accountKey, 60);

        return false;
    }
}
