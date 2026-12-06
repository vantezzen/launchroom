<?php

declare(strict_types=1);

namespace App\Console\Commands\Security;

use App\Actions\Security\StartSecurityUpdates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:security:updates')]
#[Description('Start automatic security updates for fixable findings and close the outcomes of finished ones (D140, docs/04 §15)')]
final class StartSecurityUpdatesCommand extends Command
{
    public function handle(StartSecurityUpdates $updates): int
    {
        $result = $updates->handle();
        $this->info("Closed {$result['finished']} patch(es), {$result['started']} app(s) waiting, started {$result['deployments']} deployment(s).");

        return self::SUCCESS;
    }
}
