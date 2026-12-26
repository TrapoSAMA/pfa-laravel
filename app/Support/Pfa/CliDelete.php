<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliDelete.php. See licenses/postfixadmin.

final class CliDelete extends CliTask
{
    public function execute(): int
    {
        $address = $this->id ?? $this->prompt("Which {$this->module} do you want to delete?");
        if ($address === '') {
            return 1;
        }
        if ($this->id === null && ! $this->console->confirm("Delete '$address'?")) {
            return 0;
        }
        $handler = $this->handler;

        $result = $handler->remove($address);
        if ($result['errors'] !== []) {
            $this->failure($result['errors']);
        }
        if (! $result['saved']) {
            return 1;
        }
        $this->display($result['messages']);

        return 0;
    }

    public function help(): void
    {
        $this->display("Usage: postfixadmin-cli {$this->module} delete [id]");
        $this->display("       php artisan pfa:manage {$this->module} delete [id]");
    }
}
