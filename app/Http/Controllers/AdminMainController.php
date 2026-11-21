<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;

final class AdminMainController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        if ($request->session()->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }

        $session = $request->session()->get('pfa.admin');
        if (! isset($session['username'])) {
            return redirect()->route('postfixadmin.admin.login');
        }

        abort_unless($backend->hasSupportedSchema(), 503);

        $admin = $backend->activeAdmin($session['username']);
        if ($admin === null) {
            $request->session()->forget('pfa.admin');

            return redirect()->route('postfixadmin.admin.login');
        }

        $language = $request->session()->get('pfa.language', Languages::check_language(false));
        $query = $request->query('q', '');
        $query = is_string($query) ? trim($query) : '';
        $results = [];

        if ($query !== '') {
            $allowed = $admin['superadmin'] ? list_domains() : list_domains_for_admin($admin['username']);
            if ($allowed !== []) {
                $params = ['q' => '%'.$query.'%'];
                $filter = db_in_clause('domain', $allowed, $params);
                $alias = table_by_key('alias');
                $domain = table_by_key('domain');
                $mailbox = table_by_key('mailbox');

                $results = [
                    'domain' => db_query_all("SELECT domain AS label FROM $domain WHERE domain LIKE :q AND $filter AND domain != 'ALL' ORDER BY domain LIMIT 15", $params),
                    'mailboxes' => db_query_all("SELECT username AS label FROM $mailbox WHERE username LIKE :q AND $filter ORDER BY username LIMIT 15", $params),
                    'aliases' => db_query_all("SELECT address AS label FROM $alias WHERE address LIKE :q AND $filter ORDER BY address LIMIT 15", $params),
                ];
            }
        }

        $actions = [
            [route('postfixadmin.admin.list', ['table' => 'domain']), 'pMenu_overview', 'pMain_overview'],
            [route('postfixadmin.admin.virtual'), 'pAdminMenu_list_virtual', null],
            [route('postfixadmin.admin.edit', ['table' => 'alias']), 'add_alias', 'pMain_create_alias'],
            [route('postfixadmin.admin.edit', ['table' => 'mailbox']), 'add_mailbox', 'pMain_create_mailbox'],
        ];

        if (Config::bool('alias_domain')) {
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'aliasdomain']), 'add_alias_domain', null];
        }
        if (Config::bool('fetchmail')) {
            $actions[] = [route('postfixadmin.admin.list', ['table' => 'fetchmail']), 'pMenu_fetchmail', null];
        }
        if (Config::bool('sendmail')) {
            $actions[] = [route('postfixadmin.admin.sendmail'), 'pMenu_sendmail', 'pMain_sendmail'];
            if ($admin['superadmin'] || Config::bool('sendmail_all_admins')) {
                $actions[] = [route('postfixadmin.admin.broadcast'), 'pAdminMenu_broadcast_message', null];
            }
        }
        if (Config::bool('dkim') && ($admin['superadmin'] || Config::bool('dkim_all_admins'))) {
            $actions[] = [route('postfixadmin.admin.list', ['table' => 'dkim']), 'pMenu_dkim', 'pMain_dkim'];
            $actions[] = [route('postfixadmin.admin.list', ['table' => 'dkimsigning']), 'pMenu_dkim_signing', null];
        }
        $actions[] = [route('postfixadmin.admin.edit', ['table' => 'adminpassword']), 'pMenu_password', 'pMain_password'];
        if (Config::bool('totp')) {
            $actions[] = [route('postfixadmin.admin.totp'), 'pUsersMenu_totp', null];
            $actions[] = [route('postfixadmin.admin.totp_exceptions'), 'pMenu_totp_exceptions', null];
        }
        if (Config::bool('app_passwords')) {
            $actions[] = [route('postfixadmin.admin.app_passwords'), 'pMenu_app_passwords', null];
        }
        if (Config::bool('logging')) {
            $actions[] = [route('postfixadmin.admin.log'), 'pMenu_viewlog', 'pMain_viewlog'];
        }

        if ($admin['superadmin']) {
            $actions[] = [route('postfixadmin.admin.list', ['table' => 'admin']), 'pAdminMenu_list_admin', null];
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'admin']), 'pAdminMenu_create_admin', null];
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'domain']), 'pAdminMenu_create_domain', null];
            $actions[] = [route('postfixadmin.admin.update'), 'pUpdate_title', null];
            if (app()->environment('local') && config('postfixadmin.allow_local_backup') && Config::bool('backup')) {
                $actions[] = [route('postfixadmin.admin.backup'), 'pMenu_backup', null];
            }
        }

        return view('postfixadmin.main', [
            'actions' => $actions,
            'language' => $language,
            'labels' => $backend->labels($language),
            'query' => $query,
            'results' => $results,
        ]);
    }
}
