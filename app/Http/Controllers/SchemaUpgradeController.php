<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\SchemaUpgrade;
use App\Support\SetupAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\Process\PhpExecutableFinder;

final class SchemaUpgradeController
{
    public function __invoke(Request $request, PostfixAdmin $backend, SetupAccess $access, SchemaUpgrade $upgrade): RedirectResponse
    {
        $backend->boot();
        $access->authorize($request);
        $php = (new PhpExecutableFinder)->find(false);
        abort_if($php === false, 503);

        $success = $upgrade->run($php);
        abort_if($success === null, 409);

        return redirect()->route('postfixadmin.setup')->with(
            $success ? 'pfa.admin_messages' : 'pfa.admin_errors',
            [$success ? 'Postfix Admin schema update completed.' : 'The schema update failed. Check the server logs.'],
        );
    }
}
