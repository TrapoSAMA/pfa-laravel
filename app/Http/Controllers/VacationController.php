<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use App\Support\Pfa\VacationHandler;
use App\Support\Pfa\VacationReplyIntervals;

final class VacationController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        $mailboxPortal = $request->is('users/*');
        $portal = $mailboxPortal ? 'mailbox' : 'admin';
        $session = $request->session();
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }

        $actor = $session->get("pfa.$portal.username");
        if (! is_string($actor)) {
            return redirect()->route("postfixadmin.$portal.login");
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $target = $actor;
        $roles = ['user'];
        $returnUrl = route('postfixadmin.mailbox.main');

        if (! $mailboxPortal) {
            $admin = $backend->activeAdmin($actor);
            abort_if($admin === null, 403);
            abort_unless(Config::bool('vacation_control_admin'), 403);

            $actor = $admin['username'];
            $target = $request->query('username');
            abort_unless(is_string($target) && str_contains($target, '@'), 400);
            $domain = substr($target, strrpos($target, '@') + 1);
            abort_unless($domain !== '' && check_owner($actor, $domain), 403);
            $roles = ! empty($admin['superadmin']) ? ['admin', 'global-admin'] : ['admin'];
            $returnUrl = route('postfixadmin.admin.virtual', ['domain' => $domain]);
        }

        if (! Config::bool('vacation')) {
            return redirect($returnUrl);
        }

        $table = table_by_key('mailbox');
        $account = db_query_one(
            "SELECT username, active FROM $table WHERE username = :username",
            ['username' => $target],
        );
        abort_if($account === null, 404);
        abort_if($mailboxPortal && ! in_array($account['active'], [1, '1', true, 't'], true), 403);
        $target = $account['username'];
        $handler = new VacationHandler($target);
        $intervals = VacationReplyIntervals::load(Config::read_array('vacation_choice_of_reply'), Config::read_string('vacation_config'));
        $options = array_map(static fn (string $key): string => Config::lang($key), $intervals);
        $now = new DateTimeImmutable();
        $tomorrow = $now->modify('+1 day')->setTime(23, 59, 59);
        $details = $handler->get_details() ?: [];
        $from = isset($details['activeFrom']) ? new DateTimeImmutable($details['activeFrom']) : $now;
        $until = isset($details['activeUntil']) ? new DateTimeImmutable($details['activeUntil']) : $tomorrow;
        $subject = ($details['subject'] ?? '') ?: html_entity_decode($labels['pUsersVacation_subject_text'], ENT_QUOTES, 'UTF-8');
        $body = ($details['body'] ?? '') ?: html_entity_decode($labels['pUsersVacation_body_text'], ENT_QUOTES, 'UTF-8');
        $interval = (int) ($details['interval_time'] ?? 0);
        $messages = [];
        $notice = null;

        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            abort_unless(in_array($action, ['fChange', 'fBack'], true), 400);

            if ($action === 'fBack') {
                $saved = $backend->asActor($actor, $roles, $handler->remove(...));
                $success = 'pVacation_result_removed';
            } else {
                $inputFrom = $request->input('fActiveFrom');
                $inputUntil = $request->input('fActiveUntil');
                $inputSubject = $request->input('fSubject');
                $inputBody = $request->input('fBody');
                $requested = filter_var($request->input('fInterval_Time', 0), FILTER_VALIDATE_INT);
                $interval = isset($options[$requested]) ? $requested : 0;
                abort_unless(is_string($inputSubject) && is_string($inputBody), 400);
                $from = $this->parseDate($inputFrom);
                $until = $this->parseDate($inputUntil);
                abort_unless($from !== null && $until !== null, 400);
                $subject = $inputSubject;
                $body = $inputBody;

                if ($until < $now || $until < $from) {
                    $messages[] = $labels[$until < $now ? 'pVacation_until_before_today' : 'pVacation_until_before_from'];
                    $saved = false;
                } else {
                    $saved = $backend->asActor($actor, $roles, fn (): bool => $handler->set_away($subject, $body, $interval, $from, $until));
                }
                $success = 'pVacation_result_added';
            }

            if ($saved) {
                $message = sprintf($labels[$success], $target);

                return redirect($returnUrl)->with($mailboxPortal ? 'pfa.mailbox_notice' : 'pfa.admin_messages', $mailboxPortal ? $message : [$message]);
            }
            $messages[] = sprintf($labels['pVacation_result_error'], $target);
        } else {
            $from = max($from, $now);
            $until = $until < $now ? $tomorrow : $until;
            if ($backend->asActor($actor, $roles, $handler->check_vacation(...))) {
                $notice = sprintf($labels['pUsersVacation_welcome_text'], $target);
            }
        }

        $actionUrl = route("postfixadmin.$portal.vacation", $mailboxPortal ? [] : ['username' => $target]);

        return view('postfixadmin.vacation', compact(
            'actionUrl', 'body', 'from', 'interval', 'labels', 'language', 'mailboxPortal',
            'messages', 'notice', 'options', 'returnUrl', 'subject', 'target', 'until',
        ));
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);

        return $date !== false && $date->format('Y-m-d\TH:i') === $value ? $date : null;
    }
}
