<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Support\Pfa\Languages;

final class AdminPreferenceController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse
    {
        if ($request->session()->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }

        $username = $request->session()->get('pfa.admin.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.admin.login');
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        $admin = $backend->activeAdmin($username);
        abort_if($admin === null, 403);

        $language = $request->session()->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        delete_admin_pref($admin['username'], 'alias_goto_default');

        $params = ['table' => 'alias'];
        $domain = $request->input('domain');
        if (is_string($domain) && $domain !== '') {
            $params['domain'] = $domain;
        }

        return redirect()->route('postfixadmin.admin.edit', $params)
            ->with('pfa.admin_messages', [$labels['alias_goto_default_deleted']]);
    }
}
