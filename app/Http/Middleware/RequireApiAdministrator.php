<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Pfa\Config;
use App\Support\PostfixAdmin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs after ValidatePortalSession on administrator web routes. */
final class RequireApiAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        if ($session->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }
        $username = $session->get('pfa.admin.username');
        if (! is_string($username) || $username === '') {
            return redirect()->route('postfixadmin.admin.login');
        }
        app(PostfixAdmin::class)->boot();
        abort_unless(Config::bool('api_enabled'), 404);
        abort_unless($request->routeIs('postfixadmin.admin.api_tokens') || Config::bool('api_docs_enabled'), 404);
        abort_unless($request->isSecure(), 403, 'HTTPS required.');
        abort_unless(app(PostfixAdmin::class)->hasSupportedSchema(), 503);

        return $next($request);
    }
}
