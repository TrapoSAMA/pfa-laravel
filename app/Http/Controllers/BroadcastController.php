<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\Pfa\BroadcastQueue;
use Config;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;

final class BroadcastController
{
    public function compose(Request $request, PostfixAdmin $backend): RedirectResponse|View
    {
        $context = $this->context($request, $backend);
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        [$username, $global, $domains, $labels, $language] = $context;
        $roles = $global ? ['admin', 'global-admin'] : ['admin'];
        $sender = $backend->asActor($username, $roles, fn () => smtp_get_admin_email());
        $busy = BroadcastQueue::getBusyDomains($domains);
        $available = array_values(array_diff($domains, $busy));
        $errors = [];
        $name = $subject = $message = '';

        if ($request->isMethod('POST')) {
            $action = $request->input('action', 'create');

            if ($action === 'reset') {
                BroadcastQueue::resetInactive($domains, $global, $username);

                return redirect()->route('postfixadmin.admin.broadcast');
            }
            if ($action === 'cancel') {
                $jobId = $this->id($request->input('job_id'));
                abort_unless(BroadcastQueue::requestCancel($jobId, $domains, $global, $username), 403);

                return $this->statusPage($jobId);
            }
            abort_unless($action === 'create', 400);

            $name = $request->input('name') ?? '';
            $subject = $request->input('subject') ?? '';
            $message = $request->input('message') ?? '';
            $selected = $request->input('domains', []);
            abort_unless(is_string($name) && is_string($subject) && is_string($message) && is_array($selected), 400);
            $selected = array_values(array_filter($selected, 'is_string'));
            $chosen = array_values(array_intersect($available, $selected));

            if (trim($name) === '' || trim($subject) === '' || trim($message) === '' || $selected === []) {
                $errors[] = $labels['pBroadcast_error_empty'];
            } elseif ($chosen === []) {
                $errors[] = $labels['broadcast_no_available_domains'];
            } else {
                $mailboxesOnly = $request->input('mailboxes_only') === '1';
                $recipients = BroadcastQueue::buildRecipients($chosen, $mailboxesOnly);
                if ($recipients === []) {
                    $errors[] = $labels['broadcast_no_recipients'];
                } else {
                    $jobId = BroadcastQueue::createJob($username, $sender, $name, $subject, $message, $chosen, $mailboxesOnly, $recipients);

                    return $this->statusPage($jobId)->with('pfa.admin_messages', [Config::lang_f('broadcast_queued', (string) $jobId)]);
                }
            }
        }

        $jobs = BroadcastQueue::getJobs(20, $domains, $global, $username);

        return view('postfixadmin.broadcast', compact(
            'available', 'busy', 'domains', 'errors', 'jobs', 'labels', 'language', 'message', 'name', 'sender', 'subject',
        ));
    }

    public function status(Request $request, PostfixAdmin $backend): RedirectResponse|JsonResponse|View
    {
        $context = $this->context($request, $backend);
        if ($context instanceof RedirectResponse) {
            return $context;
        }
        [$username, $global, $domains, $labels, $language] = $context;

        $jobId = $this->id($request->isMethod('POST') ? $request->input('job_id') : $request->query('id'));
        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            if ($action === 'reset') {
                BroadcastQueue::resetInactive($domains, $global, $username);

                return redirect()->route('postfixadmin.admin.broadcast');
            }

            abort_unless(BroadcastQueue::canAccessJob($jobId, $domains, $global, $username), 403);
            if ($action === 'cancel') {
                abort_unless(BroadcastQueue::requestCancel($jobId, $domains, $global, $username), 403);

                return $this->statusPage($jobId);
            }
            abort_unless(in_array($action, ['process', 'retry', 'discard'], true), 400);

            $recipientId = $action === 'process' ? 0 : $this->id($request->input('recipient_id'));
            $lock = BroadcastQueue::acquireProcessLock();
            if ($lock === null) {
                if ($action === 'process' && $request->expectsJson()) {
                    return response()->json(['busy' => true, 'csrf_token' => csrf_token()]);
                }

                return $this->statusPage($jobId)->with('pfa.admin_errors', [$labels['broadcast_unknown_action_failed']]);
            }

            try {
                if ($action !== 'process') {
                    $resolved = BroadcastQueue::resolveUnknown($jobId, $recipientId, $action, $domains, $global, $username);
                    $response = $this->statusPage($jobId);

                    return $resolved ? $response : $response->with('pfa.admin_errors', [$labels['broadcast_unknown_action_failed']]);
                }

                BroadcastQueue::recoverInterrupted($jobId);
                $result = BroadcastQueue::processNext(1, null, $jobId);
                $job = BroadcastQueue::getJob($jobId);
                $unknown = BroadcastQueue::getUnknownCount($jobId);
            } finally {
                BroadcastQueue::releaseProcessLock($lock);
            }

            if (! $request->expectsJson()) {
                return $this->statusPage($jobId);
            }

            return response()->json([
                'status' => $job['status'] ?? 'unknown',
                'sent' => (int) ($job['sent_count'] ?? 0),
                'failed' => (int) ($job['failed_count'] ?? 0),
                'cancelled' => (int) ($job['cancelled_count'] ?? 0),
                'unknown' => $unknown,
                'processed' => $result['processed'],
                'csrf_token' => csrf_token(),
            ]);
        }

        if (! BroadcastQueue::canAccessJob($jobId, $domains, $global, $username)) {
            return redirect()->route('postfixadmin.admin.broadcast')->with('pfa.admin_errors', [$labels['broadcast_job_not_found']]);
        }

        $job = BroadcastQueue::getJob($jobId);
        $size = 200;
        $lastPage = max(1, (int) ceil((int) $job['total_count'] / $size));
        $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT) ?: 1;
        $page = max(1, min($page, $lastPage));

        return view('postfixadmin.broadcast-status', [
            'activeStatuses' => BroadcastQueue::activeStatuses(),
            'domains' => BroadcastQueue::getJobDomains($jobId),
            'job' => $job,
            'labels' => $labels,
            'language' => $language,
            'page' => $page,
            'pages' => pagination_window($page, $lastPage, 2),
            'recipients' => BroadcastQueue::getRecipients($jobId, $size, ($page - 1) * $size),
            'unknownRecipients' => BroadcastQueue::getUnknownRecipients($jobId),
            'unknown' => BroadcastQueue::getUnknownCount($jobId),
        ]);
    }

    private function context(Request $request, PostfixAdmin $backend): array|RedirectResponse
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
        $global = (bool) $admin['superadmin'];
        abort_unless($global || Config::bool('sendmail_all_admins'), 403);
        if (! Config::bool('sendmail')) {
            return redirect()->route('postfixadmin.admin.main');
        }

        abort_unless(class_exists(BroadcastQueue::class), 503);
        $language = $session->get('pfa.language', Languages::check_language(false));

        return [$admin['username'], $global, list_domains_for_admin($admin['username']), $backend->labels($language), $language];
    }

    private function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        abort_unless(is_int($id) && $id > 0, 400);

        return $id;
    }

    private function statusPage(int $id): RedirectResponse
    {
        return redirect()->route('postfixadmin.admin.broadcast.status', ['id' => $id]);
    }
}
