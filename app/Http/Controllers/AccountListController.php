<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\ListCsv;
use App\Support\Pfa\DomainHandler;
use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AccountListController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|StreamedResponse|View
    {
        $session = $request->session();
        if ($session->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }
        $username = $session->get('pfa.admin.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.admin.login');
        }

        $table = $request->query('table');
        abort_unless(is_string($table) && isset(PostfixAdmin::HANDLERS[$table]) && ! in_array($table, ['adminpassword', 'mailboxname'], true), 404);
        abort_unless($backend->hasSupportedSchema(), 503);
        $admin = $backend->activeAdmin($username);
        abort_if($admin === null, 403);

        $global = (bool) $admin['superadmin'];
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $roles = $global ? ['admin', 'global-admin'] : ['admin'];

        return $backend->asActor($admin['username'], $roles, function () use ($request, $table, $admin, $global, $labels, $language): StreamedResponse|View {
            $class = PostfixAdmin::HANDLERS[$table];
            $selected = $admin['username'];
            $handler = new $class(0, $selected);
            $config = $handler->webformConfig();
            abort_unless(authentication_has_role($config['required_role']), 403);

            $admins = [];
            if ($global && $config['required_role'] !== 'global-admin') {
                $admins = array_keys(list_admins());
                $requested = $request->input('username');
                if (is_string($requested) && in_array($requested, $admins, true) && $requested !== $selected) {
                    $selected = $requested;
                    $handler = new $class(0, $selected);
                    $config = $handler->webformConfig();
                }
            }

            $key = "pfa.list.$table";
            $search = $request->query('search', $request->session()->get("$key.search", []));
            $modes = $request->query('searchmode', $request->session()->get("$key.modes", []));
            $search = is_array($search) ? array_filter($search, static fn ($value): bool => is_scalar($value) && $value !== '') : [];
            $modes = is_array($modes) ? array_filter($modes, 'is_string') : [];
            if ($request->has('reset_search')) {
                $search = $modes = [];
            }
            if ($request->query('output') !== 'csv') {
                $request->session()->put(["$key.search" => $search, "$key.modes" => $modes]);
            }

            $fields = array_filter($handler->getStruct(), static fn (array $field): bool =>
                $field['display_in_list'] && trim($field['label']) !== '' && $field['type'] !== 'pass');

            if ($request->query('output') === 'csv') {
                $handler->getList($search, $modes);
                $domain = $request->input('fDomain', $request->query('domain', $request->session()->get('pfa.virtual.domain')));

                return ListCsv::download($table, $fields, $handler->result(), $domain);
            }

            $size = max(1, (int) Config::read('page_size'));
            $pages = $handler->getPagebrowser($search, $modes);
            $requestedOffset = filter_var($request->query('limit', 0), FILTER_VALIDATE_INT);
            $offset = min(max(0, count($pages) - 1), intdiv(max(0, $requestedOffset ?: 0), $size)) * $size;
            $handler->getList($search, $modes, $size, $offset);
            $params = ['table' => $table, 'search' => $search, 'searchmode' => $modes];
            if ($admins !== []) {
                $params['username'] = $selected;
            }
            $messages = $handler->getMsg();
            $createLabel = !empty($messages['can_create']) && isset($config['create_button'])
                ? ($labels[$config['create_button']] ?? null)
                : null;
            $dns = $table === 'domain' && \App\Support\Pfa\DomainDnsStatus::configuredMode() > 0;

            return view('postfixadmin.account-list', [
                'admins' => $admins,
                'createLabel' => $createLabel,
                'dnsCount' => $dns ? $handler->countInactiveDns() : 0,
                'dnsEnabled' => $dns,
                'dnsOldest' => $dns ? $handler->oldestDnsCheck() : '',
                'fields' => $fields,
                'heading' => $labels[$messages['list_header'] ?? ''] ?? '',
                'idField' => $handler->getId_field(),
                'labels' => $labels,
                'language' => $language,
                'modernDomains' => $table === 'domain' && Config::bool('modern_ui'),
                'pagination' => page_browser_pagination($pages, $offset, $size, $params, 'main_div'),
                'params' => $params,
                'rows' => $handler->result(),
                'selected' => $selected,
                'showDomainSmtp' => $table === 'domain' && Config::bool('smtp_active_flag'),
                'canUpdateDomainSmtp' => $table === 'domain' && DomainHandler::canUpdateMailboxSmtp(),
                'simpleSearch' => ! empty($messages['show_simple_search']),
                'table' => $table,
            ]);
        });
    }
}
