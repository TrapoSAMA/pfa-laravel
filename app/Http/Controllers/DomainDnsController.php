<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\Pfa\DomainDnsStatus;
use App\Support\Pfa\DomainHandler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Support\Pfa\Languages;

final class DomainDnsController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse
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

        $params = ['table' => 'domain'];
        if (DomainDnsStatus::configuredMode() === DomainDnsStatus::CHECK_DISABLED) {
            return redirect()->route('postfixadmin.admin.list', $params);
        }

        $global = (bool) $admin['superadmin'];
        $target = $admin['username'];
        if ($global) {
            $requested = $request->input('username');
            if (is_string($requested) && $requested !== '') {
                $target = $backend->activeAdmin($requested)['username'] ?? $target;
            }
            $params['username'] = $target;
        }

        if ($request->input('search_dns_active') === '0') {
            $params['search'] = ['dns_active' => 0];
        }

        $domain = $request->input('domain', '');
        abort_unless(is_string($domain), 400);
        $backend->labels($session->get('pfa.language', Languages::check_language(false)));
        $roles = $global ? ['admin', 'global-admin'] : ['admin'];

        return $backend->asActor($admin['username'], $roles, function () use ($target, $domain, $params): RedirectResponse {
            $domains = list_domains_for_admin($target);
            $handler = new DomainHandler(0, $target);
            $status = new DomainDnsStatus(1.0, null, $handler);

            if ($domain !== '') {
                abort_unless(in_array($domain, $domains, true) && check_owner($target, $domain), 403);
                $handler->dnsStatus($domain);
                $status->refresh([$domain]);

                return redirect()->route('postfixadmin.admin.virtual', ['domain' => $domain]);
            }

            $scoped = array_filter($domains, static fn (string $allowed): bool => check_owner($target, $allowed));
            $status->refresh($scoped);

            return redirect()->route('postfixadmin.admin.list', $params);
        });
    }
}
