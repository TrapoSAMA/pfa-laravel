<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class MailboxScripts
{
    public static function runChange(string $command, string $username, string $maildir, int|string $quota): bool
    {
        $domain = explode('@', $username)[1] ?? '';
        if ($username === '' || $domain === '' || $maildir === '') {
            throw new InvalidArgumentException('Username, domain and/or maildir parameter must all be set');
        }

        $quota = max(0, (int) $quota);
        $command .= ' '.escapeshellarg($username).' '.escapeshellarg($domain).' '.escapeshellarg($maildir).' '.escapeshellarg((string) $quota);
        $firstline = exec($command, $output, $status);
        if ($status === 0) {
            return true;
        }

        error_log("Running $command yielded return value=$status, first line of output=$firstline");

        return false;
    }
}
