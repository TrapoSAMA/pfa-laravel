<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\HandlerNavigation;
use App\Support\Pfa\Languages;
use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DeleteAccountItemController
{
    public function __invoke(Request $request, PostfixAdmin $backend, DomainAliasController $domainAlias): RedirectResponse
    {
        $session = $request->session();
        $mailboxPortal = $request->is('users/*');
        $portal = $mailboxPortal ? 'mailbox' : 'admin';
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }
        $username = $session->get("pfa.$portal.username");
        if (! is_string($username)) {
            return redirect()->route("postfixadmin.$portal.login");
        }

        $table = $request->input('table');
        $id = $request->input('delete');
        abort_unless(is_string($table) && PostfixAdmin::supportsWebTable($table) && ! in_array($table, ['adminpassword', 'mailboxname'], true) && is_string($id) && $id !== '', 400);
        abort_if($mailboxPortal && !in_array($table, ['totpexception', 'fetchmail'], true), 403);
        abort_unless($backend->hasSupportedSchema(), 503);

        if ($mailboxPortal) {
            $mailbox = table_by_key('mailbox');
            $account = db_query_one("SELECT username FROM $mailbox WHERE username = :username AND active = :active", ['username' => $username, 'active' => true]);
            $roles = ['user'];
        } else {
            $account = $backend->activeAdmin($username);
            $roles = ! empty($account['superadmin']) ? ['admin', 'global-admin'] : ['admin'];
        }
        abort_if($account === null, 403);
        $username = $account['username'];
        $backend->labels($session->get('pfa.language', Languages::check_language(false)));

        if ($table === 'aliasdomain') {
            return $backend->asActor($username, $roles, fn () => $domainAlias->delete($request, $id, $username));
        }

        return $backend->asActor($username, $roles, function () use ($request, $table, $id, $username, $mailboxPortal): RedirectResponse {
            $class = PostfixAdmin::HANDLERS[$table];
            $handler = new $class(0, $username, $mailboxPortal ? 0 : 1);
            $form = $handler->webformConfig();
            abort_unless($mailboxPortal ? ! empty($form['user_hardcoded_field']) : authentication_has_role($form['required_role']), 403);
            $lookup = $handler->formLookup($id);
            $errors = $lookup['errors'];
            $messages = [];
            if ($lookup['record'] !== null) {
                abort_unless(! empty($lookup['record']['_can_delete']), 403);
                $result = $handler->remove($id);
                $errors = $result['errors'];
                $messages = $result['messages'];
            }

            return HandlerNavigation::back($request, $form['listview'] ?? '', $table, ! $mailboxPortal)->with([
                'pfa.admin_errors' => $errors,
                'pfa.admin_messages' => $messages,
            ]);
        });
    }
}
