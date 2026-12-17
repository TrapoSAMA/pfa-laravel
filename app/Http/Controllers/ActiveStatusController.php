<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\HandlerNavigation;
use App\Support\Pfa\Languages;
use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ActiveStatusController
{
    public function __invoke(Request $request, PostfixAdmin $backend, DomainAliasController $domainAlias): RedirectResponse
    {
        $session = $request->session();
        $mailboxPortal = $request->routeIs('postfixadmin.mailbox.*');
        $portal = $mailboxPortal ? 'mailbox' : 'admin';
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }

        $username = $session->get("pfa.$portal.username");
        if (! is_string($username)) {
            return redirect()->route("postfixadmin.$portal.login");
        }

        $table = $request->input('table');
        $id = $request->input('id');
        $field = $request->input('field', 'active');
        $active = $request->input('active');
        abort_unless(is_string($table) && PostfixAdmin::supportsWebTable($table) && ! in_array($table, ['adminpassword', 'mailboxname'], true) && is_string($id) && $id !== '', 400);
        abort_unless($field === 'active' || ($table === 'mailbox' && $field === 'smtp_active'), 400);
        abort_unless(is_int($active) || is_string($active), 400);
        abort_if($table !== 'aliasdomain' && ! in_array($active, ['0', '1', 0, 1], true), 400);

        abort_unless($backend->hasSupportedSchema(), 503);
        abort_unless(!$mailboxPortal || ($table === 'fetchmail' && \App\Support\Pfa\Fetchmail::userEnabled()), 403);
        $admin = $mailboxPortal ? $backend->activeMailbox($username) : $backend->activeAdmin($username);
        abort_if($admin === null, 403);
        $backend->labels($session->get('pfa.language', Languages::check_language(false)));
        $roles = ! empty($admin['superadmin']) ? ['admin', 'global-admin'] : ['admin'];
        if ($mailboxPortal) {
            $roles = ['user'];
        }

        if ($table === 'aliasdomain') {
            return $backend->asActor($admin['username'], $roles, fn () => $domainAlias->toggle($request, $id, $admin['username'], $active));
        }

        return $backend->asActor($admin['username'], $roles, function () use ($request, $mailboxPortal, $table, $id, $field, $active, $admin): RedirectResponse {
            $class = PostfixAdmin::HANDLERS[$table];
            $handler = new $class(0, $admin['username'], $mailboxPortal ? 0 : 1);
            $form = $handler->webformConfig();
            abort_unless($mailboxPortal || authentication_has_role($form['required_role']), 403);
            $struct = $handler->getStruct();
            abort_unless(isset($struct[$field]), 400);

            $lookup = $handler->formLookup($id);
            $errors = $lookup['errors'];
            $messages = [];
            if ($lookup['record'] !== null) {
                abort_unless(! empty($lookup['record']['_can_edit']), 403);
                $result = $handler->update($id, [$field => (string) $active]);
                $errors = $result['errors'];
                $messages = $result['messages'];
            }

            return HandlerNavigation::back($request, $form['listview'] ?? '', $table, !$mailboxPortal)->with([
                'pfa.admin_errors' => $errors,
                'pfa.admin_messages' => $messages,
            ]);
        });
    }
}
