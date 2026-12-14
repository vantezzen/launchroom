<?php

declare(strict_types=1);

namespace App\Console\Commands\Scaling;

use App\Actions\Scaling\EvaluateReplicaHints;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:scaling:replica-hints')]
#[Description('Find services that are CPU-bound where another replica would help (D153)')]
final class EvaluateReplicaHintsCommand extends Command
{
    public function handle(EvaluateReplicaHints $evaluate): int
    {
        $result = $evaluate->handle();

        $this->info("Evaluated {$result['evaluated']} service(s): {$result['holding']} could use another replica, {$result['cleared']} cleared.");

        return self::SUCCESS;
    }
}
