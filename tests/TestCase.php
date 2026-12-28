<?php

namespace Tests;

use App\Support\PortalSession;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function withPortalSession(array $session): static
    {
        foreach (['admin', 'mailbox'] as $portal) {
            $key = "pfa.$portal.username";
            if (! isset($session[$key])) {
                continue;
            }

            $table = table_by_key($portal);
            $role = $portal === 'admin' ? ', superadmin' : '';
            $account = db_query_one("SELECT username, password, totp_secret$role FROM $table WHERE username = ?", [$session[$key]]);
            $session["pfa.$portal"] = PortalSession::fromAccount($portal, $account);
            unset($session[$key]);
        }

        return $this->withSession($session);
    }
}
