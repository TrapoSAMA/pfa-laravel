<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Support\Pfa\Languages;

final class AdminUpdateController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|View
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
        abort_unless(! empty($admin['superadmin']), 403);

        $language = $request->session()->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        return view('postfixadmin.update-check', [
            'currentVersion' => config('postfixadmin.version'),
            'labels' => $labels,
            'language' => $language,
            'releasesUrl' => config('postfixadmin.repository_url').'/releases',
        ]);
    }
}
