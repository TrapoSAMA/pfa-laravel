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
use App\Support\Pfa\TotpPf;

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
        $global = ! empty($account['superadmin']);
        $roles = $mailbox ? ['user'] : ($global ? ['admin', 'global-admin'] : ['admin']);
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $totp = new TotpPf($portal, new Login($portal));
        $domains = ($mailbox || $global) ? [] : list_domains_for_admin($username);
        $errors = [];

        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            abort_unless(in_array($action, ['add', 'revoke'], true), 400);

            if ($action === 'revoke') {
                $id = filter_var($request->input('fId'), FILTER_VALIDATE_INT);
                abort_unless(is_int($id) && $id > 0, 400);
                $exception = $totp->getException($id);
                abort_if($exception === null, 404);
                abort_unless($global || $this->canRevoke($exception['username'], $username, $domains), 403);
                $operation = fn (): bool => $totp->deleteException($username, $id);
                $success = 'pTotp_exceptions_revoked';
            } else {
                $password = $request->input('fPassword_current');
                $ip = $request->input('fIp');
                $target = $mailbox ? $username : ($request->input('fUser') ?? '');
                $description = $request->input('fDesc');
                abort_unless(is_string($target), 400);
                if (! $mailbox && ! $global) {
                    abort_unless(in_array($this->domainOf($target), $domains, true), 403);
                }
                if (! is_string($password) || $password === '') {
                    $errors[] = $labels['pPassword_password_current_text_error'];
                }
                if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP)) {
                    $errors[] = $labels['pException_ip_error'];
                }
                if (! is_string($description) || trim($description) === '') {
                    $errors[] = $labels['pException_desc_empty_error'];
                }
                $operation = fn (): bool => $totp->addException($username, $password, $ip, $target, $description);
                $success = 'pTotp_exception_result_success';
            }

            if ($errors === []) {
                try {
                    if ($backend->asActor($username, $roles, $operation)) {
                        return redirect()->route($route)
                            ->with('pfa.admin_messages', [$labels[$success]]);
                    }
                } catch (Exception $error) {
                    $known = [
                        $labels['pPassword_password_current_text_error'],
                        $labels['pException_user_entire_domain_error'],
                        $labels['mailbox_post_totp_exception_add_failed'],
                        $labels['mailbox_post_totp_exception_delete_failed'],
                    ];
                    if (in_array($error->getMessage(), $known, true)) {
                        $errors[] = $error->getMessage();
                    } else {
                        report($error);
                    }
                }
                if ($errors === []) {
                    $errors[] = $labels['pTotp_exception_result_error'];
                }
            }
        }

        $exceptions = $global ? $totp->getAllExceptions() : $totp->getExceptionsFor($username);
        foreach ($exceptions as $index => $exception) {
            $exceptions[$index]['can_revoke'] = $global || $this->canRevoke($exception['username'], $username, $domains);
        }

        return view('postfixadmin.totp-exceptions', compact('errors', 'exceptions', 'labels', 'language', 'portal', 'route'));
    }

    private function canRevoke(?string $target, string $username, array $domains): bool
    {
        return $target !== null && ($target === $username || in_array($this->domainOf($target), $domains, true));
    }

    private function domainOf(string $target): string
    {
        $separator = strrpos($target, '@');

        return $separator === false ? $target : substr($target, $separator + 1);
    }
}
