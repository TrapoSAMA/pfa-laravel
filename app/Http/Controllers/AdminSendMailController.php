<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;

final class AdminSendMailController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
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
        if (! Config::bool('sendmail')) {
            return redirect()->route('postfixadmin.admin.main');
        }

        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $roles = ! empty($admin['superadmin']) ? ['admin', 'global-admin'] : ['admin'];
        $from = $backend->asActor($admin['username'], $roles, fn () => smtp_get_admin_email());
        $to = '';
        $subject = $labels['pSendmail_subject_text'];
        $body = Config::read_string('welcome_text');
        $errors = [];

        if ($request->isMethod('POST')) {
            $to = $request->input('fTo') ?? '';
            $subject = $request->input('fSubject') ?? '';
            $body = $request->input('fBody') ?? '';
            abort_unless(is_string($to) && is_string($subject) && is_string($body), 400);
            $to = trim($to);
            $problem = $to !== '' ? check_email($to) : '';
            if ($to === '' || $problem !== '') {
                $errors[] = $labels['pSendmail_to_text_error'];
                if ($problem !== '') {
                    $errors[] = $problem;
                }
            } elseif (smtp_mail(to: $to, from: $from, subject_or_data: $subject, body: $body)) {
                return redirect()->route('postfixadmin.admin.sendmail')->with('pfa.admin_messages', [
                    Config::lang_f('pSendmail_result_success', $to),
                ]);
            } else {
                $errors[] = Config::lang_f('pSendmail_result_error', $to);
            }
        }

        return view('postfixadmin.sendmail', compact('body', 'errors', 'from', 'labels', 'language', 'subject', 'to'));
    }
}
