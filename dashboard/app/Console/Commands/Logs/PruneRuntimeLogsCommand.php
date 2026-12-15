<?php

declare(strict_types=1);

namespace App\Console\Commands\Logs;

use App\Actions\Logs\PruneBuildLogs;
use App\Actions\Logs\PruneRuntimeLogs;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:logs:prune')]
#[Description('Delete runtime logs past their retention period or size cap (docs/08 §12), and old build and deploy logs (docs/15 §7)')]
final class PruneRuntimeLogsCommand extends Command
{
    public function handle(PruneRuntimeLogs $runtime, PruneBuildLogs $build): int
    {
        $runtimeDeleted = $runtime->handle();
        $buildDeleted = $build->handle();
        $this->info($runtimeDeleted + $buildDeleted === 0 ? 'Nothing to prune.' : "Deleted {$runtimeDeleted} runtime and {$buildDeleted} build/deploy log chunk(s).");

        return self::SUCCESS;
    }
}
