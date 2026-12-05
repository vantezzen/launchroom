<?php

declare(strict_types=1);

namespace App\Console\Commands\Imports;

use App\Actions\Imports\AdvanceImportRuns;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:imports:tick')]
#[Description('Move project imports forward and resume paused readings of their sources (docs/25 §6)')]
final class ImportsTickCommand extends Command
{
    public function handle(AdvanceImportRuns $runs): int
    {
        $runs->handle();

        return self::SUCCESS;
    }
}
