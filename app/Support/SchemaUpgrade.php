<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

final class SchemaUpgrade
{
    /** Call only after setup authorization or explicit local confirmation. */
    public function run(string $php): ?bool
    {
        $lock = Cache::lock('pfa-schema-maintenance', 330);
        if (! $lock->get()) {
            return null;
        }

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

        return $success;
    }
}
