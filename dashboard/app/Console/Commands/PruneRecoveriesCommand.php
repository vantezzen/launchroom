<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Recoveries\PruneRecoveries;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:recoveries:prune')]
#[Description('Delete recovery stories past their retention')]
final class PruneRecoveriesCommand extends Command
{
    public function handle(PruneRecoveries $prune): int
    {
        $this->components->info(sprintf('Pruned %d recovery stories.', $prune->handle()));

        return self::SUCCESS;
    }
}
