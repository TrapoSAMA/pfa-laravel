<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\Config;
use App\Support\Pfa\DatabaseBackup;
use App\Support\Pfa\MailboxForwarding;
use App\Support\Pfa\Vacation;
use Illuminate\Http\Request;

final class PortalNavigation
{
    private const ICONS = [
        'pMenu_overview' => 'grid-dots', 'pAdminMenu_list_domain' => 'list-check',
        'pAdminMenu_admin' => 'list', 'pAdminMenu_domain' => 'list-check',
        'pAdminMenu_virtual' => 'list', 'pAdminMenu_list_virtual' => 'list',
        'pAdminMenu_create_domain' => 'plus', 'add_alias' => 'circle-plus',
        'add_mailbox' => 'inbox', 'add_alias_domain' => 'circle-plus',
        'pAdminMenu_list_admin' => 'list', 'pAdminMenu_create_admin' => 'plus',
        'pMenu_fetchmail' => 'list', 'pFetchmail_new_entry' => 'circle-plus',
        'pMenu_sendmail_menu' => 'send', 'pMenu_sendmail' => 'send',
        'pAdminMenu_broadcast_message' => 'share',
        'pMenu_dkim_menu' => 'rosette-discount-check', 'pMenu_dkim' => 'rosette-discount-check',
        'pMenu_dkim_signing' => 'list', 'pDkim_new_key' => 'plus', 'pDkim_new_sign' => 'plus',
        'pMenu_tools' => 'tools', 'pMenu_maintenance' => 'settings',
        'pMenu_fetchmail_menu' => 'list',
        'pMenu_security' => 'lock', 'pMenu_password' => 'lock', 'change_password' => 'lock',
        'pMenu_totp' => 'lock', 'pUsersMenu_totp' => 'lock', 'pMenu_totp_exceptions' => 'lock',
        'pMenu_api_tokens' => 'key', 'pMenu_app_passwords' => 'lock', 'pMenu_viewlog' => 'file-text',
        'route_repair' => 'tool', 'pUpdate_title' => 'refresh', 'pAdminMenu_backup' => 'list',
        'pUsersMenu_vacation' => 'calendar-event', 'pUsersMenu_edit_alias' => 'arrow-forward',
        'pUsersMenu_edit_name' => 'user',
    ];

    public static function icon(string $label): ?string
    {
        return self::ICONS[$label] ?? null;
    }

    public static function forRequest(Request $request, PostfixAdmin $backend): ?array
    {
        $portal = $request->routeIs('postfixadmin.mailbox.*') ? 'mailbox' : 'admin';
        if (! $request->routeIs("postfixadmin.$portal.*")
            || $request->routeIs("postfixadmin.$portal.login", "postfixadmin.$portal.mfa",
                "postfixadmin.$portal.password_recover", "postfixadmin.$portal.password_change")
            || $request->session()->has("pfa.{$portal}_pending")) {
            return null;
        }

        $username = $request->session()->get("pfa.$portal.username");
        if (! is_string($username)) {
            return null;
        }

        $backend->boot();
        if ($portal === 'admin') {
            $admin = $backend->activeAdmin($username);
            if ($admin === null) {
                return null;
            }
            $items = self::adminMenu($request, (bool) $admin['superadmin']);
        } else {
            $table = table_by_key('mailbox');
            if (db_query_one("SELECT username FROM $table WHERE username = :username AND active = :active", [
                'username' => $username, 'active' => true,
            ]) === null) {
                return null;
            }
            $items = self::mailboxMenu($username);
        }

        return ['portal' => $portal, 'items' => $items, 'global' => !empty($admin['superadmin']), 'username' => $username];
    }

    private static function adminMenu(Request $request, bool $global): array
    {
        $links = array_column(self::adminActions($global), 0, 1);
        $links['pAdminMenu_list_domain'] = $links['pMenu_overview'];
        if (isset($links['pUsersMenu_totp'])) {
            $links['pMenu_totp'] = $links['pUsersMenu_totp'];
            $links['pMenu_totp_exceptions'] = route('postfixadmin.admin.list', ['table' => 'totpexception']);
        }
        if (Config::bool('api_enabled') && check_db_version(false) >= 1862) {
            $links['pMenu_api_tokens'] = route('postfixadmin.admin.api_tokens');
        }
        $domain = $request->query('domain');
        if (is_string($domain) && $domain !== '' && $domain !== '*') {
            $links['add_mailbox'] = route('postfixadmin.admin.edit', ['table' => 'mailbox', 'domain' => $domain]);
            $links['add_alias'] = route('postfixadmin.admin.edit', ['table' => 'alias', 'domain' => $domain]);
        }

        $menu = self::orderedMenu($links, [
            'pAdminMenu_admin' => ['pAdminMenu_list_admin', 'pAdminMenu_create_admin'],
            'pAdminMenu_domain' => ['pAdminMenu_list_domain', 'pAdminMenu_create_domain'],
            'pAdminMenu_virtual' => ['pAdminMenu_list_virtual', 'add_mailbox', 'add_alias', 'add_alias_domain'],
            'pMenu_dkim_menu' => ['pMenu_dkim', 'pDkim_new_key', 'pMenu_dkim_signing', 'pDkim_new_sign'],
        ]);
        $sections = self::orderedMenu($links, [
            'pMenu_fetchmail_menu' => ['pMenu_fetchmail', 'pFetchmail_new_entry'],
            'pMenu_sendmail_menu' => ['pMenu_sendmail', 'pAdminMenu_broadcast_message'],
            'pMenu_maintenance' => ['pMenu_viewlog', 'route_repair', 'pAdminMenu_backup', 'pUpdate_title'],
        ]);
        if ($sections !== []) {
            $menu[] = [
                'title' => 'pMenu_tools',
                'nested' => Config::read('admin_tools_menu') !== 'flat',
                'sections' => $sections,
            ];
        }
        $menu = [...$menu, ...self::orderedMenu($links, [
            'pMenu_security' => [...self::securityLinks('pMenu_password', 'pMenu_totp'), 'pMenu_api_tokens'],
        ])];
        $menu[array_key_last($menu)]['account'] = true;

        return $menu;
    }

    private static function mailboxMenu(string $username): array
    {
        return self::orderedMenu(array_column(self::mailboxActions($username), 0, 1), [
            'pUsersMenu_vacation', 'pUsersMenu_edit_alias', 'pUsersMenu_edit_name', 'pMenu_fetchmail',
            ...self::mailboxSecurityMenu(),
        ]);
    }

    private static function mailboxSecurityMenu(): array
    {
        $links = self::securityLinks('change_password', 'pUsersMenu_totp');

        return count($links) > 1 ? ['pMenu_security' => $links] : $links;
    }

    private static function securityLinks(string $password, string $totp): array
    {
        return Config::bool('totp')
            ? [$password, $totp, 'pMenu_totp_exceptions', 'pMenu_app_passwords']
            : [$password];
    }

    private static function orderedMenu(array $links, array $order): array
    {
        $menu = [];
        foreach ($order as $group => $entry) {
            if (is_string($entry)) {
                if (isset($links[$entry])) {
                    $menu[] = ['title' => $entry, 'url' => $links[$entry]];
                }
                continue;
            }

            $items = [];
            foreach ($entry as $title) {
                if (isset($links[$title])) {
                    $items[] = ['title' => $title, 'url' => $links[$title]];
                }
            }
            if ($items !== []) {
                $menu[] = ['title' => $group, 'items' => $items];
            }
        }

        return $menu;
    }

    public static function adminDashboardActions(bool $global): array
    {
        $dashboardLabels = [
            'pMenu_overview', 'add_alias', 'add_mailbox', 'pMenu_sendmail',
            'pMenu_dkim', 'pMenu_password', 'pMenu_viewlog',
        ];

        return array_values(array_filter(self::adminActions($global), static fn (array $action): bool =>
            in_array($action[1], $dashboardLabels, true)));
    }

    private static function adminActions(bool $global): array
    {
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
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'fetchmail']), 'pFetchmail_new_entry', null];
        }
        if (Config::bool('sendmail')) {
            $actions[] = [route('postfixadmin.admin.sendmail'), 'pMenu_sendmail', 'pMain_sendmail'];
            if ($global || Config::bool('sendmail_all_admins')) {
                $actions[] = [route('postfixadmin.admin.broadcast'), 'pAdminMenu_broadcast_message', null];
            }
        }
        if (Config::bool('dkim') && ($global || Config::bool('dkim_all_admins'))) {
            $actions[] = [route('postfixadmin.admin.list', ['table' => 'dkim']), 'pMenu_dkim', 'pMain_dkim'];
            $actions[] = [route('postfixadmin.admin.list', ['table' => 'dkimsigning']), 'pMenu_dkim_signing', null];
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'dkim']), 'pDkim_new_key', null];
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'dkimsigning']), 'pDkim_new_sign', null];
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

        if ($global) {
            $actions[] = [route('postfixadmin.admin.list', ['table' => 'admin']), 'pAdminMenu_list_admin', null];
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'admin']), 'pAdminMenu_create_admin', null];
            $actions[] = [route('postfixadmin.admin.edit', ['table' => 'domain']), 'pAdminMenu_create_domain', null];
            $actions[] = [route('postfixadmin.admin.route_repair'), 'route_repair', null];
            $actions[] = [route('postfixadmin.admin.update'), 'pUpdate_title', null];
            if (DatabaseBackup::enabled()) {
                $actions[] = [route('postfixadmin.admin.backup'), 'pAdminMenu_backup', null];
            }
        }

        return $actions;
    }

    public static function mailboxActions(string $username, bool $showVacationStatus = false): array
    {
        $actions = [];

        if (\App\Support\Pfa\Fetchmail::userEnabled()) {
            $actions[] = [route('postfixadmin.mailbox.list', ['table' => 'fetchmail']), 'pMenu_fetchmail', 'pUsersMain_fetchmail'];
        }
        if (app(Vacation::class)->supported()) {
            $onVacation = $showVacationStatus && app(Vacation::class)->isAway($username);
            $actions[] = [route('postfixadmin.mailbox.vacation'), 'pUsersMenu_vacation', $onVacation ? 'pUsersMain_vacationSet' : 'pUsersMain_vacation'];
        }
        if (MailboxForwarding::userEnabled()) {
            $actions[] = [route('postfixadmin.mailbox.edit', ['table' => 'forwarding', 'edit' => $username]), 'pUsersMenu_edit_alias', 'pUsersMain_edit_alias'];
        }
        $actions[] = [route('postfixadmin.mailbox.password'), 'change_password', 'pUsersMain_password'];
        if (MailboxName::canEdit($username)) {
            $actions[] = [route('postfixadmin.mailbox.edit', ['table' => 'mailboxname', 'edit' => $username]), 'pUsersMenu_edit_name', 'pCreate_mailbox_name_text'];
        }
        if (Config::bool('totp')) {
            $actions[] = [route('postfixadmin.mailbox.totp'), 'pUsersMenu_totp', 'pUsersMain_totp'];
            $actions[] = [route('postfixadmin.mailbox.totp_exceptions'), 'pMenu_totp_exceptions', 'pUsersMain_totp_exceptions'];
        }
        if (Config::bool('app_passwords')) {
            $actions[] = [route('postfixadmin.mailbox.app_passwords'), 'pMenu_app_passwords', 'pUsersMain_app_passwords'];
        }

        return $actions;
    }
}
