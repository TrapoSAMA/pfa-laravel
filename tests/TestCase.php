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
            $account = db_query_one("SELECT username, password FROM $table WHERE username = ?", [$session[$key]]);
            $session["pfa.$portal"] = PortalSession::fromAccount($account);
            unset($session[$key]);
        }

        return $this->withSession($session);
    }
}
