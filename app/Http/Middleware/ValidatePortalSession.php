<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Pfa\AdminTokens;
use App\Support\Pfa\Config;
use App\Support\PortalSession;
use App\Support\PostfixAdmin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ValidatePortalSession
{
    public function __construct(private readonly PostfixAdmin $backend) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('postfixadmin.admin.*', 'postfixadmin.mailbox.*')) {
            return $next($request);
        }

        $portal = $request->routeIs('postfixadmin.mailbox.*') ? 'mailbox' : 'admin';
        $session = $request->session();
        $key = "pfa.$portal";

        $demoted = false;
        foreach ([$key, "{$key}_pending"] as $sessionKey) {
            if (! $session->exists($sessionKey)) {
                continue;
            }

            $this->backend->boot();
            $state = $session->get($sessionKey);
            $current = PortalSession::current($portal, $state, $sessionKey !== $key);
            if ($current === null) {
                $session->forget([$key, "{$key}_pending"]);
                $session->regenerate(true);

                return redirect()->route("postfixadmin.$portal.login");
            }

            if ($portal === 'admin' && $sessionKey === $key) {
                if (is_array($state) && ($state['was_superadmin'] ?? false) && ! $current['was_superadmin']) {
                    $session->regenerate(true);
                    $session->put($key, $current + ['demoted' => true]);
                }
                $demoted = $session->get("$key.demoted") === true;
            }
        }

        $response = $next($request);
        if (config('postfixadmin.configured') && Config::has('api_enabled')) {
            AdminTokens::pruneIfDue();
        }
        if ($demoted && ! $request->expectsJson() && ! $request->routeIs('postfixadmin.admin.main') && $response->getStatusCode() === 403) {
            return redirect()->route('postfixadmin.admin.main');
        }

        return $response;
    }
}
