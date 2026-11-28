<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Config;
use App\Support\Pfa\DomainHandler;
use App\Support\Pfa\Languages;
use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DomainSmtpController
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
        $domain = $request->input('domain');
        $enabled = $request->input('enabled');
        abort_unless(is_string($domain) && $domain !== '' && in_array($enabled, ['0', '1'], true), 400);
        abort_unless(DomainHandler::canUpdateMailboxSmtp(), 409);
        $backend->labels($session->get('pfa.language', Languages::check_language(false)));
        $roles = $admin['superadmin'] ? ['admin', 'global-admin'] : ['admin'];

        return $backend->asActor($admin['username'], $roles, function () use ($admin, $domain, $enabled): RedirectResponse {
            $handler = new DomainHandler(0, $admin['username']);
            try {
                $count = $handler->updateMailboxSmtp($domain, $enabled === '1');
            } catch (\InvalidArgumentException) {
                abort(403);
            }

            return redirect()->route('postfixadmin.admin.list', ['table' => 'domain'], 303)
                ->with('pfa.admin_messages', [Config::lang_f('smtp_domain_updated', $count)]);
        });
    }
}
