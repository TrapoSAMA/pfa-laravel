<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class HandlerNavigation
{
    public static function back(Request $request, string $target, string $table, bool $admin = true): RedirectResponse
    {
        if ($target === 'main.php') {
            return redirect()->route('postfixadmin.admin.main');
        }
        if ($target === 'list-virtual.php') {
            return redirect()->route('postfixadmin.admin.virtual', [
                'domain' => $request->session()->get('pfa.virtual.domain'),
                'limit' => $request->session()->get('pfa.virtual.limit'),
            ]);
        }
        if ($target === 'totp-exceptions.php') {
            return redirect()->route($admin ? 'postfixadmin.admin.totp_exceptions' : 'postfixadmin.mailbox.totp_exceptions');
        }
        if (!$admin && $table === 'fetchmail') {
            return redirect()->route('postfixadmin.mailbox.list', ['table' => $table]);
        }
        if ($target === 'users/main.php' || ! $admin) {
            return redirect()->route('postfixadmin.mailbox.main');
        }

        $params = ['table' => $table];
        if (str_starts_with($target, 'list.php?')) {
            parse_str(substr($target, strlen('list.php?')), $params);
        }

        return redirect()->route('postfixadmin.admin.list', $params);
    }
}
