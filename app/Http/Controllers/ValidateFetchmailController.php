<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Config;
use App\Support\Pfa\Fetchmail;
use App\Support\Pfa\Languages;
use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ValidateFetchmailController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse
    {
        $session = $request->session();
        if ($session->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }
        $username = $session->get('pfa.admin.username');
        if (!is_string($username)) {
            return redirect()->route('postfixadmin.admin.login');
        }
        $id = $request->input('id');
        abort_unless(is_string($id) && ctype_digit($id), 400);
        abort_unless($backend->hasSupportedSchema(), 503);
        $admin = $backend->activeAdmin($username);
        abort_unless($admin !== null && Fetchmail::validationEnabled(), 403);
        $backend->labels($session->get('pfa.language', Languages::check_language(false)));
        $roles = !empty($admin['superadmin']) ? ['admin', 'global-admin'] : ['admin'];
        $status = $backend->asActor($admin['username'], $roles,
            fn () => (new Fetchmail(0, $admin['username']))->validateConnection($id));
        abort_if($status === null, 403);
        $message = Config::lang(\PostfixAdmin\Fetchmail\validationLabel($status));
        $flash = $status === 'ok' ? 'pfa.admin_messages' : 'pfa.admin_errors';

        return redirect()->route('postfixadmin.admin.list', ['table' => 'fetchmail'])->with($flash, [$message]);
    }
}
