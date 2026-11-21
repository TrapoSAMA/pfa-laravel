<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PostfixAdmin;
use App\Support\SetupAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

final class SchemaUpgradeController
{
    public function __invoke(Request $request, PostfixAdmin $backend, SetupAccess $access): RedirectResponse
    {
        $backend->boot();
        $access->authorize($request);
        $php = (new PhpExecutableFinder)->find(false);
        abort_if($php === false, 503);

        $lock = Cache::lock('pfa-schema-maintenance', 330);
        abort_unless($lock->get(), 409);

        try {
            $process = new Process([$php, base_path('scripts/pfa-upgrade.php')]);
            $process->setTimeout(300);
            $process->disableOutput();
            $success = $process->run() === 0;
        } catch (\Throwable $error) {
            report($error);
            $success = false;
        } finally {
            $lock->release();
        }

        return redirect()->route('postfixadmin.setup')->with(
            $success ? 'pfa.admin_messages' : 'pfa.admin_errors',
            [$success ? 'Postfix Admin schema update completed.' : 'The schema update failed. Check the server logs.'],
        );
    }
}
