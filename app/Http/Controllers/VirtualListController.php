<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\AliasdomainHandler;
use App\Support\Pfa\AliasHandler;
use App\Support\ListCsv;
use App\Support\PostfixAdmin;
use Config;
use App\Support\Pfa\DomainDnsStatus;
use App\Support\Pfa\DomainHandler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\Pfa\Languages;

final class VirtualListController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View|StreamedResponse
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

        $search = $request->input('search');
        $search = is_array($search) && is_string($search['_'] ?? null) ? trim($search['_']) : '';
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
        $details = $backend->asActor($admin['username'], $roles, function () use ($admin, $domain, $domains, $allDomains, $search, $active, $size, $requested, $mailboxStatus, $export, $labels) {
            $aliasHandler = new AliasHandler(0, $admin['username']);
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
                [$mailboxes] = $this->mailboxes($domains, $domain, $search, null, 0, $mailboxStatus);

                return $this->csv('mailbox', $mailboxes, $labels);
            }

            $aliasPages = $aliasHandler->getPagebrowser($aliasFilter, []);
            $aliasOffset = $this->offset($requested, $size, count($aliasPages));
            $aliasHandler->getList($aliasFilter, [], $size, $aliasOffset);
            $aliases = $aliasHandler->result();

            $domainAliases = null;
            if (Config::bool('alias_domain')) {
                $handler = new AliasdomainHandler(0, $admin['username']);
                if (! $allDomains) {
                    $handler->getList(['alias_domain' => $domain]);
                    $left = $handler->result();
                    $handler->getList(['target_domain' => $domain]);
                    $domainAliases = $left + $handler->result();
                } else {
                    $handler->getList('');
                    $domainAliases = $handler->result();
                }
            }

            if ($export === 'aliasdomain') {
                abort_if($domainAliases === null, 404);

                return $this->csv('aliasdomain', $domainAliases, $labels);
            }

            [$mailboxes, $mailPages, $mailOffset, $showMfa] = $this->mailboxes($domains, $domain, $search, $size, $requested, $mailboxStatus);

            $properties = $allDomains ? null : get_domain_properties($domain);
            $dns = ! $allDomains && DomainDnsStatus::configuredMode() > 0 ? (new DomainHandler(0, $admin['username']))->dnsStatus($domain) : [];

            return compact('aliases', 'aliasPages', 'aliasOffset', 'domainAliases', 'mailboxes', 'mailPages', 'mailOffset', 'showMfa', 'properties', 'dns');
        });

        if ($details instanceof StreamedResponse) {
            return $details;
        }

        $params = ['domain' => $domain, 'tab' => $tab, 'alias_active' => $active];
        if ($search !== '') {
            $params['search'] = ['_' => $search];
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

    private function mailboxes(array $domains, string $domain, string $search, ?int $size, int $requested, ?string $status): array
    {
        $mailbox = table_by_key('mailbox');
        $select = "$mailbox.username, $mailbox.name, $mailbox.active, $mailbox.quota, $mailbox.modified";
        if (Config::bool('smtp_active_flag')) {
            $select .= ", $mailbox.smtp_active";
        }
        $select .= ", CASE WHEN $mailbox.totp_secret IS NOT NULL AND $mailbox.totp_secret <> '' THEN 1 ELSE 0 END AS mfa";
        $from = "FROM $mailbox";
        $params = [];
        $conditions = [];
        $alias = table_by_key('alias');
        $includeAliases = Config::bool('alias_control_admin');

        if ($includeAliases) {
            $select .= ", $alias.goto";
            $from .= " LEFT JOIN $alias ON $mailbox.username = $alias.address";
        }
        if (Config::bool('password_expiration')) {
            $domainsTable = table_by_key('domain');
            $select .= ", $mailbox.password_expiry, $domainsTable.password_expiry AS domain_expiry";
            $from .= " LEFT JOIN $domainsTable ON $mailbox.domain = $domainsTable.domain";
        }
        if (Config::bool('vacation_control_admin') && Config::bool('vacation')) {
            $vacation = table_by_key('vacation');
            $select .= ", $vacation.active AS vacation_active";
            $from .= " LEFT JOIN $vacation ON $mailbox.username = $vacation.email";
        }
        if (Config::bool('used_quotas')) {
            $newTable = Config::bool('new_quota_table');
            $quota = table_by_key($newTable ? 'quota2' : 'quota');
            $select .= $newTable ? ", $quota.bytes AS used_quota" : ", $quota.current AS used_quota";
            $from .= " LEFT JOIN $quota ON $mailbox.username = $quota.username";
            if (! $newTable) {
                $conditions[] = "($quota.path = 'quota/storage' OR $quota.path IS NULL)";
            }
        }
        if ($domain !== '*') {
            $conditions[] = "$mailbox.domain = :domain";
            $params['domain'] = $domain;
        } else {
            $conditions[] = db_in_clause("$mailbox.domain", $domains, $params);
        }
        if ($status !== null) {
            $conditions[] = "$mailbox.active = :mailbox_status";
            $params['mailbox_status'] = $status === 'active';
        }
        if ($search !== '') {
            $like = db_pgsql() ? 'ILIKE' : 'LIKE';
            $match = "$mailbox.username $like :username OR $mailbox.name $like :name";
            $params['username'] = $params['name'] = '%'.$search.'%';
            if ($includeAliases) {
                $match .= " OR $alias.goto $like :goto";
                $params['goto'] = '%'.$search.'%';
            }
            $conditions[] = "($match)";
        }

        $query = $from.' WHERE '.implode(' AND ', $conditions);
        $order = "ORDER BY $mailbox.username";
        if ($size === null) {
            return [db_query_all("SELECT $select $query $order", $params)];
        }
        $pages = create_page_browser("$mailbox.username", "$query $order", $params);
        $offset = $this->offset($requested, $size, count($pages));
        $showMfa = db_query_one("SELECT 1 $query AND $mailbox.totp_secret IS NOT NULL AND $mailbox.totp_secret <> '' LIMIT 1", $params) !== null;
        $rows = db_query_all("SELECT $select $query $order LIMIT $size OFFSET $offset", $params);

        $showStatus = Config::bool('show_status');
        $delimiter = Config::read_string('recipient_delimiter');
        $vacationTarget = Config::bool('vacation') ? '@'.Config::read_string('vacation_domain') : null;
        foreach ($rows as &$row) {
            if ($showStatus) {
                $row['status_indicators'] = gen_show_status($row['username'], $domains, true);
            }
            if ($includeAliases) {
                $row['goto_mailbox'] = false;
                $row['goto_other'] = [];
                foreach (explode(',', (string) ($row['goto'] ?? '')) as $destination) {
                    if ($destination === $row['username']
                        || recipient_delimiter_base_address($destination, $delimiter) === $row['username']) {
                        $row['goto_mailbox'] = true;
                    } elseif ($destination !== '' && ($vacationTarget === null || !str_ends_with($destination, $vacationTarget))) {
                        $row['goto_other'][] = $destination;
                    }
                }
            }
        }
        unset($row);

        return [$rows, $pages, $offset, $showMfa];
    }
}
