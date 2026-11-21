<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;
use App\Support\Pfa\Languages;

final class AdminUpdateController
{
    private const RELEASES = 'https://github.com/postfixadmin/postfixadmin/releases';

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
        $currentVersion = Config::read_string('version');
        $releases = $this->fetchNewerReleases($currentVersion);

        return view('postfixadmin.update-check', [
            'currentVersion' => $currentVersion,
            'labels' => $labels,
            'language' => $language,
            'releases' => $releases,
            'releasesUrl' => self::RELEASES,
        ]);
    }

    private function fetchNewerReleases(string $currentVersion): ?array
    {
        try {
            $response = Http::accept('application/vnd.github.v3+json')
                ->withUserAgent('PostfixAdmin-UpdateCheck')
                ->withoutRedirecting()
                ->timeout(10)
                ->get('https://api.github.com/repos/postfixadmin/postfixadmin/releases', ['per_page' => 100]);
        } catch (ConnectionException) {
            return null;
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload) || ! array_is_list($payload)) {
            return null;
        }

        $releases = [];
        foreach ($payload as $release) {
            if (! is_array($release) || ! is_string($release['tag_name'] ?? null) || ! empty($release['draft']) || ! empty($release['prerelease'])) {
                continue;
            }

            $tag = $release['tag_name'];
            $version = preg_replace('/^(postfixadmin-|postfxadmin-|v)/i', '', $tag);
            if (! is_string($version) || version_compare($version, $currentVersion, '<=')) {
                continue;
            }

            $releases[] = [
                'version' => $version,
                'url' => self::RELEASES.'/tag/'.rawurlencode($tag),
                'date' => is_string($release['published_at'] ?? null) ? substr($release['published_at'], 0, 10) : '',
                'body' => is_string($release['body'] ?? null) ? $release['body'] : '',
            ];
        }

        usort($releases, static fn (array $left, array $right): int => version_compare($right['version'], $left['version']));

        return $releases;
    }
}
