<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\DomainAliases;
use App\Support\Pfa\Alias;
use App\Support\ListCsv;
use App\Support\PostfixAdmin;
use Config;
use App\Support\Pfa\DomainDnsStatus;
use App\Support\Pfa\Domain;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\Pfa\Languages;
use App\Support\Pfa\Mailbox;

final class VirtualListController
{
    public function __invoke(Request $request, PostfixAdmin $backend, DomainAliases $domainAliasStore): RedirectResponse|View|StreamedResponse
    {
        $session = $request->session();
        if ($session->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }
        $username = $session->get('pfa.admin.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.admin.login');
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        $admin = $backend->activeAdmin($username);
        abort_if($admin === null, 403);

        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $domains = list_domains_for_admin($admin['username']);
        if ($domains === []) {
            return redirect()->route('postfixadmin.admin.list', ['table' => 'domain']);
        }

        $domain = $request->input('fDomain', $request->query('domain', $session->get('pfa.virtual.domain', $domains[0])));
        $allDomains = $domain === '*';
        if (! $allDomains && (! is_string($domain) || ! in_array($domain, $domains, true) || ! check_owner($admin['username'], $domain))) {
            $session->forget('pfa.virtual.domain');

            return redirect()->route('postfixadmin.admin.list', ['table' => 'domain']);
        }

        $input = $request->array('search');
        $filters = [];
        foreach (['_', 'username', 'active'] as $field) {
            $value = $input[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $filters[$field] = trim($value);
            }
        }
        if (! in_array($filters['active'] ?? null, ['0', '1'], true)) {
            unset($filters['active']);
        }
        $search = $filters['_'] ?? '';
        $active = $request->input('alias_active', $session->get('pfa.virtual.alias_active', 'all'));
        $active = in_array($active, ['all', 'active', 'inactive'], true) ? $active : 'all';
        $modernUiEnabled = Config::bool('modern_ui');
        $defaultTab = $modernUiEnabled ? 'mailbox' : $session->get('pfa.virtual.tab', 'all');
        $tab = $request->query('tab', $defaultTab);
        $tab = in_array($tab, ['all', 'alias', 'mailbox', 'alias_domain'], true) ? $tab : 'all';
        $export = $request->query('export');
        abort_if($export !== null && ! in_array($export, ['mailbox', 'alias', 'aliasdomain'], true), 404);
        if ($export === null) {
            $session->put(['pfa.virtual.domain' => $domain, 'pfa.virtual.alias_active' => $active, 'pfa.virtual.tab' => $tab]);
        }

        $modernMailboxes = $tab === 'mailbox' && $modernUiEnabled;
        $mailboxStatus = $modernMailboxes ? $request->query('mailbox_status') : null;
        $mailboxStatus = in_array($mailboxStatus, ['active', 'inactive'], true) ? $mailboxStatus : null;

        $size = max(1, (int) Config::read('page_size'));
        $requested = filter_var($request->input('limit', 0), FILTER_VALIDATE_INT) ?: 0;
        if ($export === null) {
            $session->put('pfa.virtual.limit', max(0, $requested));
        }
        $global = ! empty($admin['superadmin']);
        $roles = $global ? ['admin', 'global-admin'] : ['admin'];
        $details = $backend->asActor($admin['username'], $roles, function () use ($admin, $domain, $domains, $allDomains, $filters, $search, $active, $size, $requested, $mailboxStatus, $export, $labels, $domainAliasStore) {
            $mailboxStore = new Mailbox(0, $admin['username']);
            $aliasHandler = new Alias(0, $admin['username']);
            $aliasHandler->webformConfig();
            $aliasFilter = $allDomains ? [] : ['domain' => $domain];
            if ($search !== '') {
                $aliasFilter['_'] = $search;
            }
            if ($active !== 'all') {
                $aliasFilter['active'] = $active === 'active';
            }
            if ($export === 'alias') {
                $aliasHandler->getList($aliasFilter);

                return $this->csv('alias', $aliasHandler->result(), $labels);
            }
            if ($export === 'mailbox') {
                [$mailboxes] = $mailboxStore->overview($domains, $domain, $filters, null, 0, $mailboxStatus);

                return $this->csv('mailbox', $mailboxes, $labels);
            }

            $aliasPages = $aliasHandler->getPagebrowser($aliasFilter, []);
            $aliasOffset = $this->offset($requested, $size, count($aliasPages));
            $aliasHandler->getList($aliasFilter, [], $size, $aliasOffset);
            $aliases = $aliasHandler->result();

            $domainAliases = Config::bool('alias_domain')
                ? $domainAliasStore->rows($domains, $allDomains ? null : $domain)
                : null;

            if ($export === 'aliasdomain') {
                abort_if($domainAliases === null, 404);

                return $this->csv('aliasdomain', $domainAliases, $labels);
            }

            [$mailboxes, $mailPages, $mailOffset, $showMfa] = $mailboxStore->overview($domains, $domain, $filters, $size, $requested, $mailboxStatus);

            $properties = $allDomains ? null : get_domain_properties($domain);
            $dns = ! $allDomains && DomainDnsStatus::configuredMode() > 0 ? (new Domain(0, $admin['username']))->dnsStatus($domain) : [];

            return compact('aliases', 'aliasPages', 'aliasOffset', 'domainAliases', 'mailboxes', 'mailPages', 'mailOffset', 'showMfa', 'properties', 'dns');
        });

        if ($details instanceof StreamedResponse) {
            return $details;
        }

        $params = ['domain' => $domain, 'tab' => $tab, 'alias_active' => $active];
        if ($filters !== []) {
            $params['search'] = $filters;
        }

        if ($mailboxStatus !== null) {
            $params['mailbox_status'] = $mailboxStatus;
        }

        return view('postfixadmin.virtual-list', $details + [
            'aliasPagination' => page_browser_pagination($details['aliasPages'], $details['aliasOffset'], $size, $params, 'aliases'),
            'mailPagination' => page_browser_pagination($details['mailPages'], $details['mailOffset'], $size, $params, 'mailboxes'),
            'quota' => Config::bool('quota'),
            'showUsage' => Config::bool('used_quotas'),
            'expiry' => Config::bool('password_expiration'),
            'showVacation' => Config::bool('vacation_control_admin') && Config::bool('vacation'),
            'showSmtp' => Config::bool('smtp_active_flag'),
            'showAliases' => Config::bool('alias_control_admin'),
            'showStatus' => Config::bool('show_status'),
            'editMailboxAlias' => Config::bool($global ? 'alias_control' : 'alias_control_admin'),
        ] + compact('active', 'allDomains', 'domain', 'domains', 'labels', 'language', 'params', 'search', 'tab', 'modernMailboxes', 'modernUiEnabled', 'mailboxStatus'));
    }

    private function csv(string $table, array $rows, array $labels): StreamedResponse
    {
        $columns = match ($table) {
            'mailbox' => ['username' => 'pOverview_mailbox_username', 'name' => 'name', 'active' => 'active', 'modified' => 'last_modified'],
            'alias' => ['address' => 'alias', 'domain' => 'domain', 'description' => 'description', 'goto' => 'to', 'active' => 'active'],
            'aliasdomain' => ['alias_domain' => 'pCreate_alias_domain_alias', 'target_domain' => 'pCreate_alias_domain_target', 'description' => 'description', 'active' => 'active'],
        };

        if ($table === 'mailbox' && Config::bool('alias_control_admin')) {
            $columns['goto'] = 'to';
        }
        if ($table === 'mailbox' && Config::bool('quota')) {
            $columns['quota'] = 'pOverview_mailbox_quota';
            foreach ($rows as &$row) {
                $row['quota'] = divide_quota($row['quota']);
            }
            unset($row);
        }
        $fields = [];
        foreach ($columns as $column => $label) {
            $fields[$column] = ['label' => $labels[$label]];
        }

        return ListCsv::download($table, $fields, $rows, null);
    }

    private function offset(int $requested, int $size, int $pages): int
    {
        return min(max(0, $pages - 1), intdiv(max(0, $requested), $size)) * $size;
    }
}
