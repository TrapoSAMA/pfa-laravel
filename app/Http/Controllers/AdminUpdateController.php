<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
        $currentVersion = (string) config('postfixadmin.version');

        return view('postfixadmin.update-check', [
            'currentVersion' => $currentVersion,
            'labels' => $labels,
            'language' => $language,
            'changes' => $this->releaseChanges((string) config('postfixadmin.package_version')),
        ]);
    }

    private function releaseChanges(string $version): ?string
    {
        $path = base_path('CHANGELOG.md');
        if (! is_readable($path)) {
            return null;
        }

        $changelog = file_get_contents($path);
        $heading = preg_quote($version, '~');
        if ($changelog === false || preg_match("~^##\h+$heading(?:\h+\([^\r\n]*\))?\h*\R(.*?)(?=^##\h|\z)~ms", $changelog, $section) !== 1) {
            return null;
        }

        return Str::markdown(trim($section[1]), ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }
}
