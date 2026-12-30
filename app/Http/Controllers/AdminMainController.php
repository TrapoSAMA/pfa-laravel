<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\PortalNavigation;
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
                $alias = table_by_key('alias_base');
                $domain = table_by_key('domain');
                $mailbox = table_by_key('mailbox');

                $results = [
                    'domain' => db_query_all("SELECT domain AS label FROM $domain WHERE domain LIKE :q AND $filter AND domain != 'ALL' ORDER BY domain LIMIT 15", $params),
                    'mailboxes' => db_query_all("SELECT username AS label FROM $mailbox WHERE username LIKE :q AND $filter ORDER BY username LIMIT 15", $params),
                    'aliases' => db_query_all("SELECT address AS label FROM $alias WHERE address LIKE :q AND $filter ORDER BY address LIMIT 15", $params),
                ];
            }
        }

        $actions = PortalNavigation::adminDashboardActions((bool) $admin['superadmin']);

        return view('postfixadmin.main', [
            'actions' => $actions,
            'language' => $language,
            'labels' => $backend->labels($language),
            'query' => $query,
            'results' => $results,
        ]);
    }
}
