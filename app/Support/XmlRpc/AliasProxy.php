<?php

declare(strict_types=1);

namespace App\Support\XmlRpc;

// Derived from Postfix Admin public/xmlrpc.php, GPL-2.0-or-later.

use App\Support\Pfa\Alias;

final class AliasProxy
{
    public function __construct(private readonly string $username) {}

    /**
     * @return array - array of aliases this user has. Array may be empty.
     */
    public function get()
    {
        $row = (new Alias(0, $this->username, 0))->find($this->username);

        return $row === null ? false : ($row['goto'] ?? []);
    }

    /**
     * @param array of email addresses (Strings)
     * @param string flag to set ('forward_and_store' or 'remote_only')
     * @return boolean true
     */
    public function update($addresses, $flags)
    {
        $ah = new Alias(0, $this->username, 0);
        $values = ['goto' => $addresses];

        if ($flags == 'forward_and_store') {
            $values['goto_mailbox'] = 1;
        } elseif ($flags == 'remote_only') {
            $values['goto_mailbox'] = 0;
        } else {
            return false; # invalid parameter
        }

        return $ah->update($this->username, $values)['saved'];
    }

    /**
     * @return boolean true if the user has 'store_and_forward' set.
     * (i.e. their email address is also in the alias table). IF it returns false, then it's 'remote_only'
     */
    public function hasStoreAndForward()
    {
        $row = (new Alias(0, $this->username, 0))->find($this->username);

        return ($row['goto_mailbox'] ?? 0) == 1;
    }
}
