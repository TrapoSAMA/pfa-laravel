<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliResetmfa.php. See licenses/postfixadmin.

use Exception;

/** Reset MFA for an existing administrator or mailbox from the local CLI. */
class CliResetmfa extends Shell
{
    public function execute()
    {
        if (!in_array($this->handler_to_use, [Admin::class, MailboxHandler::class], true)
            || count($this->args) !== 1
            || array_diff(array_keys($this->params), ['webroot'])
        ) {
            $this->help();
            return 1;
        }

        $handler = new $this->handler_to_use();
        if (!$handler->init($this->args[0])) {
            $this->err($handler->errormsg);
            return 1;
        }

        $username = $handler->result()[$handler->getId_field()];
        try {
            if ($handler instanceof Admin) {
                if (!$handler->resetMfa()) {
                    $this->err(Config::lang_f('pTOTP_reset_failed', $username));
                    return 1;
                }
            } else {
                (new TotpPf('mailbox', new Login('mailbox')))->removeTotpFromUser($username);
            }
        } catch (Exception $e) {
            $this->err(Config::lang_f('pTOTP_reset_failed', $username));
            return 1;
        }

        $this->out(Config::lang_f('pTOTP_reset_success', $username));
        return 0;
    }

    public function help()
    {
        $this->out('Usage: postfixadmin-cli <admin|mailbox> resetmfa <address>');
        $this->out('Remove the MFA secret from an existing account, even when web reset is disabled.');
    }
}
