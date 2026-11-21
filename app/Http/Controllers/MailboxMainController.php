<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use App\Support\Pfa\MailboxnameHandler;
use App\Support\Pfa\VacationHandler;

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
        $actions = [];

        if (Config::bool('vacation')) {
            $onVacation = (new VacationHandler($username))->check_vacation();
            $actions[] = [route('postfixadmin.mailbox.vacation'), 'pUsersMenu_vacation', $onVacation ? 'pUsersMain_vacationSet' : 'pUsersMain_vacation'];
        }
        if (Config::bool('edit_alias')) {
            $actions[] = [route('postfixadmin.mailbox.edit', ['table' => 'alias', 'edit' => $username]), 'pUsersMenu_edit_alias', 'pUsersMain_edit_alias'];
        }
        $actions[] = [route('postfixadmin.mailbox.password'), 'change_password', 'pUsersMain_password'];
        if (MailboxnameHandler::userCanEditName($username)) {
            $actions[] = [route('postfixadmin.mailbox.edit', ['table' => 'mailboxname', 'edit' => $username]), 'pUsersMenu_edit_name', 'pCreate_mailbox_name_text'];
        }
        if (Config::bool('totp')) {
            $actions[] = [route('postfixadmin.mailbox.totp'), 'pUsersMenu_totp', 'pUsersMain_totp'];
            $actions[] = [route('postfixadmin.mailbox.totp_exceptions'), 'pMenu_totp_exceptions', 'pUsersMain_totp_exceptions'];
        }
        if (Config::bool('app_passwords')) {
            $actions[] = [route('postfixadmin.mailbox.app_passwords'), 'pMenu_app_passwords', 'pUsersMain_app_passwords'];
        }

        return view('postfixadmin.mailbox-main', [
            'actions' => $actions,
            'labels' => $labels,
            'language' => $language,
        ]);
    }
}
