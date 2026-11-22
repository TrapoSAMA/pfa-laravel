<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\PortalNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;

final class MailboxMainController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        if ($request->session()->has('pfa.mailbox_pending')) {
            return redirect()->route('postfixadmin.mailbox.mfa');
        }

        $username = $request->session()->get('pfa.mailbox.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.mailbox.login');
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        $table = table_by_key('mailbox');
        $account = db_query_one(
            "SELECT username FROM $table WHERE username = :username AND active = :active",
            ['username' => $username, 'active' => true],
        );
        if ($account === null) {
            $request->session()->forget('pfa.mailbox');

            return redirect()->route('postfixadmin.mailbox.login');
        }

        $language = $request->session()->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $username = $account['username'];
        $actions = PortalNavigation::mailboxActions($username, showVacationStatus: true);

        return view('postfixadmin.mailbox-main', [
            'actions' => $actions,
            'labels' => $labels,
            'language' => $language,
        ]);
    }
}
