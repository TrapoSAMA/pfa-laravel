<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;

final class AdminLogController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        if ($request->session()->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }

        $username = $request->session()->get('pfa.admin.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.admin.login');
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        $admin = $backend->activeAdmin($username);
        abort_if($admin === null, 403);

        $global = (bool) $admin['superadmin'];
        $domains = $global ? list_domains() : list_domains_for_admin($admin['username']);
        $domain = $request->input('fDomain', $domains[0] ?? '*');
        abort_unless($domain === '*' || in_array($domain, $domains, true), 403);

        $defaultSize = max(1, (int) Config::read('page_size'));
        $sizes = array_unique([10, 25, 50, 100, 1000, $defaultSize]);
        sort($sizes);
        $requested = filter_var($request->input('page_size', $request->session()->get('pfa.log_page_size', $defaultSize)), FILTER_VALIDATE_INT);
        $pageSize = in_array($requested, $sizes, true) ? $requested : $defaultSize;
        $request->session()->put('pfa.log_page_size', $pageSize);

        $page = $request->isMethod('POST') ? 1 : filter_var($request->query('page', 1), FILTER_VALIDATE_INT);
        abort_unless(is_int($page) && $page >= 1, 400);

        $table = table_by_key('log');
        $params = [];
        $condition = viewlog_domain_condition($domain === '*', $global, $domain, $domains, $params);
        $where = $condition === '' ? '' : "WHERE $condition";
        $count = (int) (db_query_one("SELECT COUNT(*) AS total FROM $table $where", $params)['total'] ?? 0);
        $lastPage = max(1, (int) ceil($count / $pageSize));
        abort_if($page > $lastPage, 404);

        $offset = ($page - 1) * $pageSize;
        $timestamp = db_pgsql() ? 'extract(epoch FROM timestamp) AS timestamp' : 'timestamp';
        $rows = db_query_all(
            "SELECT $timestamp, username, domain, action, data FROM $table $where ORDER BY timestamp DESC LIMIT $pageSize OFFSET $offset",
            $params,
        );

        $language = $request->session()->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);

        return view('postfixadmin.viewlog', [
            'domains' => $domains,
            'domain' => $domain,
            'labels' => $labels,
            'language' => $language,
            'lastPage' => $lastPage,
            'page' => $page,
            'pageSize' => $pageSize,
            'pages' => pagination_window($page, $lastPage, 5),
            'postgres' => db_pgsql(),
            'rows' => $rows,
            'sizes' => $sizes,
        ]);
    }
}
