<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;
use PDO;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AdminBackupController
{
    private const TABLES = [
        'admin', 'config', 'domain', 'domain_admins', 'alias_domain', 'alias',
        'dkim', 'dkim_signing', 'fetchmail', 'log', 'mailbox', 'mailbox_app_password',
        'quota', 'quota2', 'totp_exception_address', 'vacation', 'vacation_notification',
    ];

    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|StreamedResponse|View
    {
        abort_unless(app()->environment('local') && config('postfixadmin.allow_local_backup'), 404);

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

        if (! Config::bool('backup')) {
            return redirect()->route('postfixadmin.admin.main');
        }

        if ($request->isMethod('GET')) {
            $language = $session->get('pfa.language', Languages::check_language(false));

            return view('postfixadmin.backup', ['language' => $language, 'supported' => db_mysql(), 'labels' => $backend->labels($language)]);
        }

        abort_unless(db_mysql(), 501);

        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Could not open a temporary backup file.');
        }

        try {
            $this->writeDump(db_connect(), $file, (string) config('postfixadmin.version'));
            $length = ftell($file);
            if ($length === false || ! rewind($file)) {
                throw new RuntimeException('Could not read the temporary backup file.');
            }
        } catch (Throwable $error) {
            fclose($file);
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
        ]);
    }

    /** @param resource $file */
    private function writeDump(PDO $db, $file, string $version): void
    {
        $this->write($file, "-- Postfix Admin $version\n-- Date: ".date(DATE_ATOM)."\n\n");
        $tables = array_map('table_by_key', self::TABLES);

        foreach ($tables as $table) {
            $statement = $db->query("SHOW CREATE TABLE $table");
            $schema = $statement === false ? false : $statement->fetch(PDO::FETCH_NUM);
            if (! isset($schema[1])) {
                throw new RuntimeException('Could not read backup table metadata.');
            }
            $this->write($file, $schema[1].";\n\n");
        }

        foreach ($tables as $table) {
            $rows = $db->query("SELECT * FROM $table");
            if ($rows === false) {
                throw new RuntimeException('Could not read backup table rows.');
            }

            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $columns = array_map(static fn (string $column): string => '`'.str_replace('`', '``', $column).'`', array_keys($row));
                $values = array_map(static function ($value) use ($db): string {
                    if ($value === null) {
                        return 'NULL';
                    }
                    $quoted = $db->quote((string) $value);
                    if ($quoted === false) {
                        throw new RuntimeException('Could not quote a backup field.');
                    }

                    return $quoted;
                }, array_values($row));

                $this->write($file, "INSERT INTO $table (".implode(', ', $columns).') VALUES ('.implode(', ', $values).");\n");
            }
        }
    }

    /** @param resource $file */
    private function write($file, string $bytes): void
    {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the temporary backup file.');
        }
    }
}
