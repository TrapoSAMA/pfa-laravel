<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\AdminHandler;
use App\Support\PostfixAdmin;
use App\Support\SetupAccess;
use App\Support\Pfa\DatabaseIntegrityChecker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Throwable;

final class SetupController
{
    public function __invoke(Request $request, PostfixAdmin $backend, SetupAccess $access): View
    {
        $error = null;
        $hash = null;
        $hashError = null;
        $integrity = null;
        $created = false;
        $setupPassword = false;
        $connected = false;
        $schema = null;

        try {
            $backend->boot();
            $setupPassword = $access->configured();
            $connected = db_connect() instanceof \PDO;
            $table = table_by_key('config');
            $row = db_query_one("SELECT value FROM $table WHERE name = :name", ['name' => 'version']);
            $schema = isset($row['value']) ? (int) $row['value'] : null;
        } catch (Throwable $failure) {
            if ($request->isMethod('POST') && $request->input('action') !== 'hash') {
                abort(503);
            }
        }

        if ($request->isMethod('POST')) {
            $action = $request->input('action');
            abort_unless(in_array($action, ['hash', 'integrity', 'create-admin'], true), 400);

            if ($action === 'hash') {
                $password = $request->input('new_setup_password');
                abort_unless(is_string($password) && strlen($password) >= 5 && strlen($password) <= 72 && ! str_contains($password, "\0"), 400);
                $confirmation = $request->input('new_setup_password_confirmation');
                if (!is_string($confirmation) || $password !== $confirmation) {
                    $hashError = 'The two passwords differ!';
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                }
            } else {
                $access->authorize($request);
                abort_unless($backend->hasSupportedSchema(), 409);
                $backend->labels('en');

                if ($action === 'integrity') {
                    $integrity = (new DatabaseIntegrityChecker)->check();
                } else {
                    $username = $request->input('username');
                    $password = $request->input('password');
                    $confirmation = $request->input('password2');
                    abort_unless(is_string($username) && is_string($password) && is_string($confirmation), 400);
                    $lock = Cache::lock('pfa-schema-maintenance', 330);
                    abort_unless($lock->get(), 409);
                    try {
                        [$created, $error] = $this->createAdmin($username, $password, $confirmation);
                    } finally {
                        $lock->release();
                    }
                }
            }
        }

        return view('postfixadmin.setup', [
            'language' => 'en',
            'extensions' => array_map('extension_loaded', ['mbstring', 'openssl', 'pdo', 'simplexml', 'session']),
        ] + compact('connected', 'created', 'error', 'hash', 'hashError', 'integrity', 'schema', 'setupPassword'));
    }

    private function createAdmin(string $username, string $password, string $confirmation): array
    {
        if (! defined('POSTFIXADMIN_SETUP')) {
            define('POSTFIXADMIN_SETUP', 1);
        }

        $handler = new AdminHandler(1, 'setup.php');
        $values = ['username' => $username, 'password' => $password, 'password2' => $confirmation, 'superadmin' => 1, 'domains' => [], 'active' => 1];
        if (! $handler->init($username) || ! $handler->set($values)) {
            return [false, $handler->errormsg];
        }

        $table = table_by_key('domain');
        if (db_query_one("SELECT domain FROM $table WHERE domain = :domain", ['domain' => 'ALL']) === null) {
            db_insert('domain', ['domain' => 'ALL', 'description' => '', 'transport' => '']);
        }

        return [$handler->save(), $handler->errormsg];
    }
}
