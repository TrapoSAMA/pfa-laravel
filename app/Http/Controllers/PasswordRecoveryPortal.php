<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;

final class PasswordRecoveryPortal
{
    public static function fromRequest(Request $request): string
    {
        return match ($request->route()?->getName()) {
            'postfixadmin.admin.password_recover', 'postfixadmin.admin.password_change' => 'admin',
            'postfixadmin.mailbox.password_recover', 'postfixadmin.mailbox.password_change' => 'mailbox',
            default => abort(404),
        };
    }
}
