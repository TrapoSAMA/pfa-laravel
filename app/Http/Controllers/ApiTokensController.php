<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\AdminTokens;
use App\Support\Pfa\ApiSecurity;
use App\Support\Pfa\Config;
use App\Support\Pfa\Languages;
use App\Support\PostfixAdmin;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;

final class ApiTokensController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse|Response
    {
        $session = $request->session();
        /** @var string $username */
        $username = $session->get('pfa.admin.username');
        $language = $session->get('pfa.language', Languages::check_language(false));
        if (! is_string($language)) {
            $language = 'en';
        }
        $labels = $backend->labels($language);
        $manager = new AdminTokens($username);
        $key = 'pfa.api_token.'.hash('sha256', $username);
        $formId = $session->get($key.'.form');
        $secret = null;
        $error = null;
        if ($request->isMethod('post')) {
            $id = filter_var($request->post('id'), FILTER_VALIDATE_INT);
            $days = filter_var($request->post('days'), FILTER_VALIDATE_INT);
            $action = $request->post('action');
            if ($action === 'create' && (! is_string($formId) || $request->post('form_id') !== $formId)) {
                $pending = $session->get($key.'.issued');
                if (is_string($pending)) {
                    $session->flash($key.'.issued', $pending);
                }

                return redirect()->route('postfixadmin.admin.api_tokens', [], 303);
            }
            if (in_array($action, ['renew', 'revoke'], true) && (! is_int($id) || $id < 1)) {
                abort(400);
            }
            if (! in_array($action, ['create', 'renew', 'revoke', 'revoke_all'], true)) {
                abort(400);
            }
            $ip = (string) $request->ip();
            $operation = 'token.'.$action;
            $revoking = in_array($action, ['revoke', 'revoke_all'], true);
            $retry = ApiSecurity::retryAfter('admin:'.hash('sha256', $username).($revoking ? ':revoke' : ':issue'),
                $revoking ? 'api_rate_limit' : 'api_issuance_limit');
            if ($retry > 0) {
                ApiSecurity::audit($operation, $ip, 429, $username);
                abort(429, 'Too many requests.', ['Retry-After' => (string) $retry]);
            }
            $code = $request->post('fTOTP_code') ?? '';
            $networks = $request->post('allowed_ips') ?? '';
            $name = $request->post('name') ?? '';
            $abilities = $request->post('abilities', []);
            if (! is_string($name) || ! is_array($abilities) || ! is_string($code) || ! is_string($networks)) {
                abort(400);
            }
            try {
                if ($action === 'revoke_all') {
                    $manager->revokeMine();
                    $session->forget($key);
                    ApiSecurity::audit($operation, $ip, 303, $username);

                    return redirect()->route('postfixadmin.admin.api_tokens', [], 303);
                }
                if ($action === 'revoke') {
                    $manager->revoke((int) $id);
                    ApiSecurity::audit($operation, $ip, 303, $username, (int) $id);

                    return redirect()->route('postfixadmin.admin.api_tokens', [], 303);
                }
                $secret = match ($action) {
                    'create' => $manager->create($name, $abilities, $days ?: 0, $networks, $code),
                    'renew' => $manager->renew((int) $id, $days ?: 0, $code),
                };
                ApiSecurity::audit($operation, $ip, 303, $username, (int) explode('|', $secret, 2)[0]);
                if (Config::bool('api_notify_issuance')) {
                    $manager->notifyIssuance($action === 'renew', $ip);
                }
                // Consume the form before redirecting so replaying a POST cannot issue a second token.
                $session->forget($key.'.form');
                $session->flash($key.'.issued', Crypt::encryptString($secret));

                return redirect()->route('postfixadmin.admin.api_tokens', [], 303);
            } catch (ModelNotFoundException $exception) {
                ApiSecurity::audit($operation, $ip, 404, $username);
                throw $exception;
            } catch (DomainException $exception) {
                ApiSecurity::audit($operation, $ip, 422, $username);
                $error = $exception->getMessage() === 'api_token_limit'
                    ? $labels['api_token_limit'].' ('.ApiSecurity::limit('api_max_tokens').')'
                    : Config::lang_f('invalid_value_given', $labels[$exception->getMessage()]);
            }
        } elseif ($request->isMethod('GET')) {
            $issued = $session->pull($key.'.issued');
            if (is_string($issued)) {
                $secret = Crypt::decryptString($issued);
            }
        }

        if (! is_string($formId)) {
            $formId = bin2hex(random_bytes(24));
            $session->put($key.'.form', $formId);
        }

        $tokens = $manager->tokens();

        return response()->view('postfixadmin.api-tokens', [
            'language' => $language, 'labels' => $labels, 'tokens' => $tokens,
            'addresses' => ApiSecurity::addresses($tokens),
            'docsEnabled' => Config::bool('api_docs_enabled'),
            'available' => $manager->available(), 'maxDays' => AdminTokens::MAX_DAYS,
            'requiresTotp' => $manager->requiresTotp(), 'formId' => $formId, 'secret' => $secret, 'error' => $error,
        ], $error === null ? 200 : 422);
    }
}
