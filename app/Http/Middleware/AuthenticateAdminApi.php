<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AdminAccessToken;
use App\Models\ApiAdmin;
use App\Support\Pfa\AdminTokens;
use App\Support\Pfa\ApiSecurity;
use App\Support\Pfa\Config;
use App\Support\PostfixAdmin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AuthenticateAdminApi
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('postfixadmin.configured') === true, 404);
        app(PostfixAdmin::class)->boot();
        abort_unless(Config::bool('api_enabled'), 404);

        $ip = (string) $request->ip();
        $actor = null;
        $id = null;
        $status = 500;
        try {
            $this->throttle('invalid:'.$ip, 'api_auth_failure_limit', false);
            $this->throttle('ip:'.$ip, 'api_ip_rate_limit');
            $this->throttle('global', 'api_global_rate_limit');
            abort_unless($request->isSecure(), 403, 'HTTPS required.');
            $maxBytes = ApiSecurity::limit('api_max_request_bytes');
            abort_if((int) $request->header('Content-Length') > $maxBytes || strlen($request->getContent()) > $maxBytes, 413);
            abort_unless(app(PostfixAdmin::class)->hasSupportedSchema(), 503);
            AdminTokens::pruneIfDue();
            // Only the named availability route is public. Keep the shared limits and audit.
            if ($request->routeIs('api.v1.index')) {
                $response = $next($request);
                $status = $response->getStatusCode();

                return $response;
            }
            $admin = $request->user('sanctum');
            $token = $admin instanceof ApiAdmin ? $admin->currentAccessToken() : null;
            if (! $token instanceof AdminAccessToken) {
                abort(401, 'Unauthenticated.', ['WWW-Authenticate' => 'Bearer']);
            }
            $actor = $token->tokenable_id;
            $id = $token->id;
            abort_unless(ApiSecurity::permits($token->allowed_ips, $ip), 403);
            $this->throttle('token:'.$id, 'api_rate_limit');
            if ($request->isMethod('DELETE')) {
                $this->throttle('delete:'.hash('sha256', $actor), 'api_delete_limit');
            }
            if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
                $token->forceFill(['last_used_at' => now()])->save();
            }
            ApiSecurity::recordAddress($actor, $id, $ip);
            Auth::shouldUse('sanctum');
            $response = $next($request);
            $status = $response->getStatusCode();

            return $response;
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();
            if ($status === 401 || $status === 403) {
                ApiSecurity::retryAfter('invalid:'.$ip, 'api_auth_failure_limit');
            }
            throw $exception;
        } finally {
            ApiSecurity::audit((string) $request->route()?->getName(), $ip, $status, $actor, $id);
        }
    }

    private function throttle(string $key, string $setting, bool $consume = true): void
    {
        $retry = ApiSecurity::retryAfter($key, $setting, $consume);
        if ($retry > 0) {
            abort(429, 'Too many requests.', ['Retry-After' => (string) $retry]);
        }
    }
}
