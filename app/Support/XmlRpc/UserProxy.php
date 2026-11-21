<?php

declare(strict_types=1);

namespace App\Support\XmlRpc;

// Derived from Postfix Admin public/xmlrpc.php, GPL-2.0-or-later.

use App\Support\Pfa\Login;
use App\Support\Pfa\MailboxHandler;

final class UserProxy
{
    public function __construct(private readonly string $username) {}

    /**
     * @param string $old_password
     * @param string $new_password
     * @return boolean true on success
     */
    public function changePassword($old_password, $new_password)
    {
        $uh = new MailboxHandler();
        $username = $this->username;

        if (empty($username)) {
            throw new \Exception("not logged in? invalid session");
        }

        if (!$uh->init($username)) {
            return false; // user doesn't exist.
        }

        $login = new Login('mailbox');

        try {
            return $login->changePassword($username, $new_password, $old_password);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * @param string $username
     * @param string $password
     * @return boolean true if successful.
     */
    public function login($username, $password)
    {
        $login = new Login('mailbox');
        return $login->login($username, $password);
    }
}
