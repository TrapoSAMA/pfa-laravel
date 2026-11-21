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

final class MailboxPasswordController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        if ($request->session()->has('pfa.mailbox_pending')) {
            return redirect()->route('postfixadmin.mailbox.mfa');
        }

        $username = $request->session()->get('pfa.mailbox.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.mailbox.login');
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        $language = $request->session()->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $messages = [];

        if ($request->isMethod('POST')) {
            if ($request->has('fCancel')) {
                return redirect()->route('postfixadmin.mailbox.main');
            }

            $current = $request->input('fPassword_current');
            $password = $request->input('fPassword');
            $confirmation = $request->input('fPassword2');
            $login = new Login('mailbox');

            if (! is_string($password) || $password === '' || $password !== $confirmation) {
                $messages[] = $labels['pPassword_password_text_error'];
            } else {
                $messages = array_map(static fn ($message): string => (string) $message, validate_password($password));
            }

            if (! is_string($current) || ! $login->login($username, $current)) {
                $messages[] = $labels['pPassword_password_current_text_error'];
            }

            if ($messages === []) {
                $previous = $_SESSION ?? null;
                $_SESSION['sessid'] = ['username' => $username, 'roles' => ['user'], 'mfa_complete' => true];
                try {
                    if ($login->changePassword($username, $password, $current)) {
                        $request->session()->regenerate(true);

                        return redirect()->route('postfixadmin.mailbox.main')
                            ->with('pfa.mailbox_notice', Config::lang_f('pPassword_result_success', $username));
                    }
                } catch (Exception $error) {
                    foreach (['mailbox_postpassword_failed', 'pEdit_mailbox_result_error', 'pPassword_password_current_text_error'] as $key) {
                        if ($error->getMessage() === $labels[$key]) {
                            $messages[] = $labels[$key];
                            break;
                        }
                    }
                    if ($messages === []) {
                        report($error);
                    }
                } finally {
                    if ($previous === null) {
                        unset($_SESSION);
                    } else {
                        $_SESSION = $previous;
                    }
                }

                if ($messages === []) {
                    $messages[] = Config::lang_f('pPassword_result_error', $username);
                }
            }
        }

        return view('postfixadmin.mailbox-password', compact('username', 'language', 'labels', 'messages'));
    }
}
