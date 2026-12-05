<?php

declare(strict_types=1);

namespace App\Console\Commands\Imports;

use App\Actions\Imports\PurgeImportRuns;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:imports:purge')]
#[Description('Delete what ended imports read from their sources, 7 days after the end (docs/25 §7)')]
final class PurgeImportsCommand extends Command
{
    public function handle(PurgeImportRuns $purge): int
    {
        $purge->handle();

        return self::SUCCESS;
    }
}
