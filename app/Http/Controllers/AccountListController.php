<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\DomainAliases;
use App\Support\ListCsv;
use App\Support\Pfa\AccountRead;
use App\Support\Pfa\Domain;
use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use App\Support\Pfa\Languages;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AccountListController
{
    public function __invoke(Request $request, PostfixAdmin $backend, DomainAliases $domainAliases): RedirectResponse|StreamedResponse|View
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
        abort_unless(is_string($table) && PostfixAdmin::supportsWebTable($table) && ! in_array($table, ['adminpassword', 'mailboxname'], true), 404);
        abort_unless($backend->hasSupportedSchema(), 503);
        $admin = $backend->activeAdmin($username);
        abort_if($admin === null, 403);

        $global = (bool) $admin['superadmin'];
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $roles = $global ? ['admin', 'global-admin'] : ['admin'];

        return $backend->asActor($admin['username'], $roles, function () use ($request, $table, $admin, $global, $labels, $language, $domainAliases): StreamedResponse|View {
            $selected = $admin['username'];
            $class = PostfixAdmin::HANDLERS[$table] ?? null;
            $handler = $class === null ? null : new $class(0, $selected);
            $config = $handler?->webformConfig() ?? ['required_role' => 'admin', 'create_button' => 'add_alias_domain'];
            abort_unless(authentication_has_role($config['required_role']), 403);

            $admins = [];
            if ($global && $config['required_role'] !== 'global-admin') {
                $admins = array_keys(list_admins());
                $requested = $request->input('username');
                if (is_string($requested) && in_array($requested, $admins, true) && $requested !== $selected) {
                    $selected = $requested;
                    if ($class !== null) {
                        $handler = new $class(0, $selected);
                        $config = $handler->webformConfig();
                    }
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

            $domains = $handler === null ? list_domains_for_admin($selected) : [];
            $fields = $handler === null ? $domainAliases->listFields($domains) : array_filter($handler->getStruct(), static fn (array $field): bool =>
                $field['display_in_list'] && trim($field['label']) !== '' && $field['type'] !== 'pass');
            try {
                $query = $handler === null ? $domainAliases->filteredList($domains, $search, $modes) : null;
            } catch (InvalidArgumentException) {
                abort(400);
            }

            if ($request->query('output') === 'csv') {
                if ($query !== null) {
                    return ListCsv::download($table, $fields, $domainAliases->listRows($query, $fields), null);
                }

                try {
                    if ($handler instanceof AccountRead) {
                        $rows = $handler->search($search, $modes);
                    } else {
                        $handler->getList($search, $modes);
                        $rows = $handler->result();
                    }
                } catch (InvalidArgumentException) {
                    abort(400);
                }
                $domain = in_array($table, ['dkim', 'dkimsigning', 'domain'], true) ? null : $request->input('fDomain', $request->query('domain', $request->session()->get('pfa.virtual.domain')));

                return ListCsv::download($table, $fields, $rows, $domain);
            }

            $size = max(1, (int) Config::read('page_size'));
            try {
                $pages = $query !== null ? $domainAliases->listPages($query) : ($handler instanceof AccountRead ? $handler->pages($search, $modes) : $handler->getPagebrowser($search, $modes));
            } catch (InvalidArgumentException) {
                abort(400);
            }
            $requestedOffset = filter_var($request->query('limit', 0), FILTER_VALIDATE_INT);
            $offset = min(max(0, count($pages) - 1), intdiv(max(0, $requestedOffset ?: 0), $size)) * $size;
            if ($query !== null) {
                $rows = $domainAliases->listRows($query->limit($size)->offset($offset), $fields);
            } elseif ($handler instanceof AccountRead) {
                $rows = $handler->search($search, $modes, $size, $offset);
            } else {
                $handler->getList($search, $modes, $size, $offset);
                $rows = $handler->result();
            }
            $params = ['table' => $table, 'search' => $search, 'searchmode' => $modes];
            if ($admins !== []) {
                $params['username'] = $selected;
            }
            $messages = $handler?->getMsg() ?? [
                'list_header' => 'pOverview_alias_domain_title',
                'can_create' => true,
                'show_simple_search' => true,
            ];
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
                'idField' => $handler?->getId_field() ?? 'alias_domain',
                'labels' => $labels,
                'language' => $language,
                'modernDomains' => $table === 'domain' && Config::bool('modern_ui'),
                'pagination' => page_browser_pagination($pages, $offset, $size, $params, 'main_div'),
                'params' => $params,
                'rows' => $rows,
                'selected' => $selected,
                'showDomainSmtp' => $table === 'domain' && Config::bool('smtp_active_flag'),
                'canUpdateDomainSmtp' => $table === 'domain' && Domain::canUpdateMailboxSmtp(),
                'simpleSearch' => ! empty($messages['show_simple_search']),
                'table' => $table,
            ]);
        });
    }
}
