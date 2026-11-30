<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use App\Support\Pfa\TotpException;

final class TotpExceptionsController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        $session = $request->session();
        $mailbox = $request->is('users/*');
        $portal = $mailbox ? 'mailbox' : 'admin';
        $route = "postfixadmin.$portal.totp_exceptions";
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }

        $username = $session->get("pfa.$portal.username");
        if (! is_string($username)) {
            return redirect()->route("postfixadmin.$portal.login");
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        if ($mailbox) {
            $table = table_by_key('mailbox');
            $account = db_query_one("SELECT username FROM $table WHERE username = :username AND active = :active", [
                'username' => $username,
                'active' => true,
            ]);
        } else {
            $account = $backend->activeAdmin($username);
        }
        abort_if($account === null, 403);
        if (! Config::bool('totp')) {
            return redirect()->route("postfixadmin.$portal.main");
        }

        $username = $account['username'];
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $errors = [];
        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            abort_unless(in_array($action, ['add', 'revoke'], true), 400);
            $operation = new TotpException((int) ($action === 'add'), $username, (int) ! $mailbox);

            if ($action === 'revoke') {
                $id = filter_var($request->input('fId'), FILTER_VALIDATE_INT);
                abort_unless(is_int($id) && $id > 0, 400);
                $row = $operation->find((string) $id);
                abort_if($row === null, 404);
                abort_unless(! empty($row['_can_delete']), 403);
                $result = $operation->remove((string) $id, dedicated: true);
                $success = 'pTotp_exceptions_revoked';
            } else {
                $target = $mailbox ? $username : ($request->input('fUser') ?? '');
                abort_unless(is_string($target), 400);
                abort_unless($operation->mayTarget($target === '' ? null : $target), 403);
                $result = $operation->replaceException([
                    'username' => $target,
                    'password_current' => $request->input('fPassword_current'),
                    'ip' => $request->input('fIp'),
                    'description' => $request->input('fDesc'),
                ]);
                $success = 'pTotp_exception_result_success';
            }

            if ($result['saved']) {
                return redirect()->route($route)->with('pfa.admin_messages', [$labels[$success]]);
            }
            $errors = $result['errors'] ?: [$labels['pTotp_exception_result_error']];
        }

        $list = new TotpException(0, $username, (int) ! $mailbox);
        $exceptions = array_map(static fn (array $row): array => $row + ['can_revoke' => ! empty($row['_can_delete'])], $list->dedicatedRows());

        return view('postfixadmin.totp-exceptions', compact('errors', 'exceptions', 'labels', 'language', 'portal', 'route'));
    }
}
