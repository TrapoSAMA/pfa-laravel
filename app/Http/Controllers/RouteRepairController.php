<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\Languages;
use App\Support\Pfa\RouteIntegrity;
use App\Support\PostfixAdmin;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;

final class RouteRepairController
{
    public function __invoke(Request $request, PostfixAdmin $backend, RouteIntegrity $integrity): RedirectResponse|View
    {
        $session = $request->session();
        if ($session->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }
        $actor = $session->get('pfa.admin.username');
        if (! is_string($actor)) {
            return redirect()->route('postfixadmin.admin.login');
        }
        abort_unless($backend->hasSupportedSchema(), 503);
        abort_unless(! empty($backend->activeAdmin($actor)['superadmin']), 403);
        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);

        return $backend->asActor($actor, ['admin', 'global-admin'], function () use ($request, $actor, $session, $integrity, $language, $labels) {
            $data = compact('language', 'labels');
            $key = 'pfa.route_repair';
            $route = 'postfixadmin.admin.route_repair';
            try {
                if ($request->isMethod('get')) {
                    $scan = $integrity->globalScan($actor);

                    return view('postfixadmin.route-repair', $data + $scan + ['confirmation' => null]);
                }
                $operation = $request->input('operation');
                if ($operation === 'apply') {
                    $pending = $session->get($key);
                    if (! is_array($pending) || $pending['actor'] !== $actor
                        || $pending['token'] !== $request->input('confirmation') || $pending['expires'] < time()) {
                        throw new DomainException;
                    }
                    $session->forget($key);
                    $actions = $integrity->repair($actor, $pending['review']);

                    return redirect()->route($route)->with('pfa.admin_messages', [
                        $labels['route_repaired'].' ('.count($actions).')',
                    ]);
                }
                if (! in_array($operation, ['preview', 'all'], true) || ! is_string($request->input('revision'))) {
                    throw new InvalidArgumentException;
                }
                $indices = $request->input('selected', []);
                if (! is_array($indices) || ! array_is_list($indices)) {
                    throw new InvalidArgumentException;
                }
                $review = $integrity->previewSelection($actor, $request->input('revision'), $operation === 'all' ? null : $indices);
                $token = bin2hex(random_bytes(24));
                $session->put($key, compact('actor', 'review', 'token') + ['expires' => time() + 900]);

                return view('postfixadmin.route-repair', $data + ['routes' => $review, 'confirmation' => $token]);
            } catch (DomainException|InvalidArgumentException) {
                return redirect()->route($route)->with('pfa.admin_errors', [$labels['route_retry']]);
            } catch (RuntimeException $error) {
                report($error);

                return redirect()->route($route)->with('pfa.admin_errors', [$labels['pFetchmail_database_save_error']]);
            }
        });
    }
}
