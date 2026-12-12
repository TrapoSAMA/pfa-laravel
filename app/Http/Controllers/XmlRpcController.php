<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\XmlRpc\AliasProxy;
use App\Support\XmlRpc\LoginProxy;
use App\Support\XmlRpc\UserProxy;
use App\Support\XmlRpc\VacationProxy;
use Config;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Support\Pfa\Login;
use App\Support\Pfa\TotpPf;
use App\Support\Pfa\Vacation;
use Zend_XmlRpc_Request;
use Zend_XmlRpc_Server;

final class XmlRpcController
{
    public function __invoke(Request $request, PostfixAdmin $backend, Vacation $vacation): Response
    {
        $backend->boot();
        if (! Config::bool('xmlrpc_enabled')) {
            return response('xmlrpc support disabled', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        abort_unless($request->isMethod('POST'), 405);
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0]));
        abort_unless(in_array($type, ['text/xml', 'application/xml'], true), 415);
        abort_if($request->headers->has('Origin') || $request->header('Sec-Fetch-Site') === 'cross-site', 403);
        $content = $request->getContent();
        abort_if(strlen($content) > 1024 * 1024, 413);
        abort_unless($backend->hasSupportedSchema(), 503);
        $backend->labels('en');

        abort_unless(class_exists(Zend_XmlRpc_Server::class), 503);
        $rpcRequest = new Zend_XmlRpc_Request;
        $rpcRequest->loadXml($content);
        $server = new Zend_XmlRpc_Server;

        $session = $request->session();
        $username = $session->get('pfa.xmlrpc.username');
        if (is_string($username)) {
            $mailbox = table_by_key('mailbox');
            $account = db_query_one("SELECT username FROM $mailbox WHERE username = :username AND active = :active", ['username' => $username, 'active' => true]);
            if ($account === null || (new TotpPf('mailbox', new Login('mailbox')))->usesTOTP($username)) {
                $session->forget('pfa.xmlrpc.username');
                $username = null;
            }
        }

        if (! is_string($username)) {
            $server->setClass(new LoginProxy($session, (string) $request->ip()), 'login');
            $result = $server->handle($rpcRequest);
        } else {
            $server->setClass(new UserProxy($username, (string) $request->ip()), 'user');
            $server->setClass(new VacationProxy($username, $vacation), 'vacation');
            $server->setClass(new AliasProxy($username), 'alias');
            $result = $backend->asActor($username, ['user'], fn () => $server->handle($rpcRequest));
        }

        return response((string) $result, 200, ['Content-Type' => 'text/xml; charset=UTF-8']);
    }
}
