<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use App\Support\Pfa\Login;

final class AppPasswordsController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        $portal = $request->is('users/*') ? 'mailbox' : 'admin';
        $session = $request->session();
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }
        $username = $session->get("pfa.$portal.username");
        if (! is_string($username)) {
            return redirect()->route("postfixadmin.$portal.login");
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        if ($portal === 'admin') {
            $account = $backend->activeAdmin($username);
        } else {
            $mailbox = table_by_key('mailbox');
            $account = db_query_one("SELECT username FROM $mailbox WHERE username = :username AND active = :active", ['username' => $username, 'active' => true]);
        }
        abort_if($account === null, 403);
        if (! Config::bool('app_passwords')) {
            return redirect()->route("postfixadmin.$portal.main");
        }

        $username = $account['username'];
        $global = ! empty($account['superadmin']);
        $roles = $portal === 'mailbox' ? ['user'] : ($global ? ['admin', 'global-admin'] : ['admin']);
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $route = "postfixadmin.$portal.app_passwords";
        $table = table_by_key('mailbox_app_password');
        $errors = [];

        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            abort_unless(in_array($action, ['add', 'revoke'], true), 400);
            if ($action === 'revoke') {
                $id = filter_var($request->input('fAppId'), FILTER_VALIDATE_INT);
                abort_unless(is_int($id) && $id > 0, 400);
                $removed = db_execute("DELETE FROM $table WHERE id = :id AND username = :username", ['id' => $id, 'username' => $username]);
                if ($removed === 1) {
                    return redirect()->route($route)->with('pfa.admin_messages', [$labels['pTotp_exceptions_revoked']]);
                }
                $errors[] = Config::lang_f('pPassword_result_error', $username);
            } else {
                $current = $request->input('fPassword_current');
                $description = $request->input('fAppDesc');
                $password = $request->input('fAppPass');
                if (! is_string($current) || $current === '') {
                    $errors[] = $labels['pPassword_password_current_text_error'];
                }
                if (! is_string($description) || trim($description) === '') {
                    $errors[] = $labels['pException_desc_empty_error'];
                }
                if (! is_string($password) || $password === '' || $password === '0') {
                    $errors[] = $labels['pAppPassAdd_pass_empty_error'];
                }

                if ($errors === []) {
                    $login = new Login($portal);
                    try {
                        if ($backend->asActor($username, $roles, fn (): bool => $login->addAppPassword($username, $current, $description, $password))) {
                            return redirect()->route($route)->with('pfa.admin_messages', [$labels['pAppPassAdd_result_success']]);
                        }
                    } catch (Exception $error) {
                        $known = [$labels['pPassword_password_current_text_error'], $labels['mailbox_postapppassword_failed']];
                        if (in_array($error->getMessage(), $known, true)) {
                            $errors[] = $error->getMessage();
                        } else {
                            report($error);
                        }
                    }

                    if ($errors === []) {
                        $errors[] = Config::lang_f('pAppPassAdd_result_error', $username);
                    }
                }
            }
        }

        $where = $global ? '' : 'WHERE username = :username';
        $passwords = db_query_all("SELECT id, username, description FROM $table $where ORDER BY username, id", $global ? [] : ['username' => $username]);

        return view('postfixadmin.app-passwords', compact('errors', 'labels', 'language', 'passwords', 'portal', 'route', 'username'));
    }
}
