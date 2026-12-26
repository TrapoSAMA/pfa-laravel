<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliResetmfa.php. See licenses/postfixadmin.

use Exception;

/** Reset MFA for an existing administrator or mailbox from the local CLI. */
final class CliResetmfa extends CliTask
{
    public function execute(): int
    {
        if (! in_array($this->handler::class, [Admin::class, Mailbox::class], true)
            || $this->id === null
        ) {
            $this->help();

            return 1;
        }

        $handler = $this->handler;
        $row = $handler->find($this->id);
        if ($row === null) {
            $this->failure($handler->notFoundMessage());

            return 1;
        }
        $username = $row[$handler->getId_field()];
        try {
            if (! $handler->resetMfa($username)) {
                $this->failure(Config::lang_f('pTOTP_reset_failed', $username));

                return 1;
            }
        } catch (Exception $e) {
            $this->failure(Config::lang_f('pTOTP_reset_failed', $username));

            return 1;
        }

        $this->display(Config::lang_f('pTOTP_reset_success', $username));

        return 0;
    }

    public function help(): void
    {
        $this->display('Usage: postfixadmin-cli <admin|mailbox> resetmfa <address>');
        $this->display('Remove the MFA secret from an existing account, even when web reset is disabled.');
    }
}
