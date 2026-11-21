<?php

declare(strict_types=1);

namespace App\Support\XmlRpc;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\Pfa\Login;
use App\Support\Pfa\TotpPf;

final class LoginProxy
{
    public function __construct(private readonly Session $session, private readonly string $ip) {}

    /**
     * @param string $username
     * @param string $password
     * @return boolean
     */
    public function login(string $username, string $password): bool
    {
        $key = 'pfa-xmlrpc-login:'.$this->ip;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return false;
        }

        if (! (new TotpPf('mailbox', new Login('mailbox')))->passwordOnlyLogin($username, $password)) {
            RateLimiter::hit($key, 60);

            return false;
        }

        RateLimiter::clear($key);
        $this->session->regenerate(true);
        $this->session->put('pfa.xmlrpc.username', $username);

        return true;
    }
}
