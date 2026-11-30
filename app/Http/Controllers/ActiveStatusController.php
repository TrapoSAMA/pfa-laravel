<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\HandlerNavigation;
use App\Support\PostfixAdmin;
use App\Support\Pfa\AccountWrite;
use App\Support\Pfa\AccountRead;
use App\Support\Pfa\Alias;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Support\Pfa\Languages;

final class ActiveStatusController
{
    public function __invoke(Request $request, PostfixAdmin $backend, DomainAliasController $domainAlias): RedirectResponse
    {
        $session = $request->session();
        if ($session->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }

        $username = $session->get('pfa.admin.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.admin.login');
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
        $admin = $backend->activeAdmin($username);
        abort_if($admin === null, 403);
        $backend->labels($session->get('pfa.language', Languages::check_language(false)));
        $roles = ! empty($admin['superadmin']) ? ['admin', 'global-admin'] : ['admin'];

        if ($table === 'aliasdomain') {
            return $backend->asActor($admin['username'], $roles, fn () => $domainAlias->toggle($request, $id, $admin['username'], $active));
        }

        return $backend->asActor($admin['username'], $roles, function () use ($request, $table, $id, $field, $active, $admin): RedirectResponse {
            $class = PostfixAdmin::HANDLERS[$table];
            $handler = new $class(0, $admin['username']);
            $form = $handler->webformConfig();
            abort_unless(authentication_has_role($form['required_role']), 403);
            $struct = $handler->getStruct();
            abort_unless(isset($struct[$field]), 400);

            $domain = ($handler instanceof AccountRead && ! ($handler instanceof Alias)) ? $handler->find($id) : null;
            if (($handler instanceof AccountRead && ! ($handler instanceof Alias)) ? $domain !== null : $handler->init($id)) {
                abort_unless(! empty(($domain ?? $handler->result())['_can_edit']), 403);
                if ($handler instanceof AccountWrite) {
                    $result = $handler->update($id, [$field => (string) $active]);
                    $handler->errormsg = $result['errors'];
                    $handler->infomsg = $result['messages'];
                } elseif ($handler->set([$field => (string) $active])) {
                    $handler->save();
                }
            } elseif (($handler instanceof AccountRead && ! ($handler instanceof Alias))) {
                $handler->errormsg[$handler->getId_field()] = $handler->notFoundMessage();
            }

            return HandlerNavigation::back($request, $form['listview'] ?? '', $table)->with([
                'pfa.admin_errors' => $handler->errormsg,
                'pfa.admin_messages' => $handler->infomsg,
            ]);
        });
    }
}
