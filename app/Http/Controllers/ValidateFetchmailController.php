<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Config;
use App\Support\Pfa\Fetchmail;
use App\Support\Pfa\Languages;
use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ValidateFetchmailController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse
    {
        $session = $request->session();
        $mailboxPortal = $request->routeIs('postfixadmin.mailbox.*');
        $portal = $mailboxPortal ? 'mailbox' : 'admin';
        if ($request->isMethod('GET') && !$mailboxPortal && $session->get('pfa.fetchmail_oauth.portal') === 'mailbox') {
            return redirect()->route('postfixadmin.mailbox.fetchmail.callback', $request->only('state', 'code'));
        }
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }
        $username = $session->get("pfa.$portal.username");
        if (!is_string($username)) {
            return redirect()->route("postfixadmin.$portal.login");
        }
        $flow = null;
        $code = '';
        if ($request->isMethod('GET')) {
            $flow = $session->pull('pfa.fetchmail_oauth');
            $state = $request->query('state');
            abort_unless(is_array($flow) && $flow['portal'] === $portal && $flow['actor'] === $username && $flow['expires'] >= time()
                && is_string($state) && hash_equals($flow['state'], $state), 403);
            $code = $request->query('code', '');
            abort_unless(is_string($code), 400);
        }
        $id = $flow['id'] ?? $request->input('id');
        abort_unless(is_string($id) && ctype_digit($id), 400);
        abort_unless($backend->hasSupportedSchema(), 503);
        abort_unless(!$mailboxPortal || (\App\Support\Pfa\Fetchmail::userEnabled()), 403);
        $admin = $mailboxPortal ? $backend->activeMailbox($username) : $backend->activeAdmin($username);
        abort_unless($admin !== null && Fetchmail::validationEnabled(), 403);
        $backend->labels($session->get('pfa.language', Languages::check_language(false)));
        $roles = !empty($admin['superadmin']) ? ['admin', 'global-admin'] : ['admin'];
        if ($mailboxPortal) {
            $roles = ['user'];
        }
        $status = $backend->asActor($admin['username'], $roles,
            fn () => (new Fetchmail(0, $admin['username'], $mailboxPortal ? 0 : 1))->authorizeConnection($id, $flow, $code));
        if (is_array($status)) {
            $session->put('pfa.fetchmail_oauth', $status['flow'] + ['actor' => $username, 'portal' => $portal]);

            return redirect()->away($status['url']);
        }
        abort_if($status === null, 403);
        $message = Config::lang(\App\Support\Pfa\FetchmailTransport::validationLabel($status));
        $flash = $status === 'ok' ? 'pfa.admin_messages' : 'pfa.admin_errors';

        return redirect()->route("postfixadmin.$portal.list", ['table' => 'fetchmail'])->with($flash, [$message]);
    }
}
