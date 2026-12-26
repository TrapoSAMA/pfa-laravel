<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

use RuntimeException;

final class VacationException extends RuntimeException
{
    private function __construct(string $message, int $status)
    {
        parent::__construct($message, $status);
    }

    public static function messageData(string $message): self
    {
        return new self($message, 65);
    }

    public static function configuration(string $message): self
    {
        return new self($message, 78);
    }
}
