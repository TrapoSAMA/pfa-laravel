<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\Pfa\DatabaseBackup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AdminBackupController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|StreamedResponse|View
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
        abort_unless(! empty($admin['superadmin']), 403);

        abort_unless(DatabaseBackup::enabled(), 404);

        if ($request->isMethod('GET')) {
            $language = $session->get('pfa.language', Languages::check_language(false));

            return view('postfixadmin.backup', ['language' => $language, 'labels' => $backend->labels($language)]);
        }

        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Could not open a temporary backup file.');
        }

        try {
            (new DatabaseBackup())->dump($file);
            $length = ftell($file);
            if ($length === false || ! rewind($file)) {
                throw new RuntimeException('Could not read the temporary backup file.');
            }
        } catch (Throwable $error) {
            fclose($file);
            if (db_pgsql()) {
                report($error);
                abort(503, 'PostgreSQL export failed. Check pg_dump availability, version and database permissions.');
            }
            throw $error;
        }

        return response()->streamDownload(static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, 'postfixadmin-'.date('Ymd-His').'.sql', [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Length' => (string) $length,
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
