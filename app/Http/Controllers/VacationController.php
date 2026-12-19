<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Languages;
use App\Support\Pfa\Vacation;
use App\Support\PostfixAdmin;
use Config;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class VacationController
{
    public function __invoke(Request $request, PostfixAdmin $backend, Vacation $vacation): RedirectResponse|View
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
        $returnUrl = route('postfixadmin.mailbox.main');

        if (! $mailboxPortal) {
            $admin = $backend->activeAdmin($actor);
            abort_if($admin === null, 403);

            $actor = $admin['username'];
            $target = $request->query('username');
            abort_unless(is_string($target) && str_contains($target, '@'), 400);
            $domain = substr($target, strrpos($target, '@') + 1);
            $returnUrl = route('postfixadmin.admin.virtual', ['domain' => $domain]);
        }

        abort_unless($vacation->allows($actor, $target, ! $mailboxPortal), 403);
        if (! Config::bool('vacation')) {
            return redirect($returnUrl);
        }

        $account = $vacation->mailbox($target);
        abort_if($account === null, 404);
        abort_if($mailboxPortal && ! in_array($account->active, [1, '1', true, 't'], true), 403);
        $target = $account->username;
        $now = new DateTimeImmutable;
        $tomorrow = $now->modify('+1 day')->setTime(23, 59, 59);
        $details = $vacation->details($target) ?: [];
        $from = isset($details['activeFrom']) ? new DateTimeImmutable($details['activeFrom']) : $now;
        $until = isset($details['activeUntil']) ? new DateTimeImmutable($details['activeUntil']) : $tomorrow;
        $subject = ($details['subject'] ?? '') ?: html_entity_decode($labels['pUsersVacation_subject_text'], ENT_QUOTES, 'UTF-8');
        $body = ($details['body'] ?? '') ?: html_entity_decode($labels['pUsersVacation_body_text'], ENT_QUOTES, 'UTF-8');
        $interval = (int) ($details['interval_time'] ?? 0);
        $form = $vacation->intervalForm($interval);
        $messages = [];
        $notice = null;

        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            abort_unless(in_array($action, ['fChange', 'fBack'], true), 400);

            if ($action === 'fBack') {
                $saved = $vacation->disable($actor, $target, ! $mailboxPortal);
                $success = 'pVacation_result_removed';
            } else {
                $inputFrom = $request->input('fActiveFrom');
                $inputUntil = $request->input('fActiveUntil');
                $inputSubject = $request->input('fSubject');
                $inputBody = $request->input('fBody');
                foreach (['selection' => 'fInterval_Time', 'amount' => 'fIntervalAmount', 'unit' => 'fIntervalUnit'] as $key => $field) {
                    $input = $request->input($field, '');
                    abort_unless(is_scalar($input) || $input === null, 400);
                    $form[$key] = (string) $input;
                }
                $interval = $vacation->intervalSeconds($form['selection'], $form['amount'], $form['unit'], $interval);
                abort_unless(is_string($inputSubject) && is_string($inputBody), 400);
                $from = $this->parseDate($inputFrom);
                $until = $this->parseDate($inputUntil);
                abort_unless($from !== null && $until !== null, 400);
                $subject = $inputSubject;
                $body = $inputBody;

                $dateError = $vacation->dateError($from, $until, $now);
                if ($interval === null) {
                    $messages[] = sprintf($labels['invalid_value_given'], $labels['pVacation_reply_delay_time']);
                    $saved = false;
                } elseif ($dateError !== null) {
                    $messages[] = $labels[$dateError];
                    $saved = false;
                } else {
                    $saved = $vacation->enable($actor, $target, ! $mailboxPortal, $subject, $body, $interval, $from, $until, $now);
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
            if ($vacation->isAway($target)) {
                $notice = sprintf($labels['pUsersVacation_welcome_text'], $target);
            }
        }

        $actionUrl = route("postfixadmin.$portal.vacation", $mailboxPortal ? [] : ['username' => $target]);

        return view('postfixadmin.vacation', compact(
            'actionUrl', 'body', 'from', 'form', 'labels', 'language', 'mailboxPortal',
            'messages', 'notice', 'returnUrl', 'subject', 'target', 'until',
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
