<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Hibernation\PruneHibernationEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('launchroom:hibernation:prune')]
#[Description('Delete hibernation events past their retention')]
final class PruneHibernationEventsCommand extends Command
{
    public function handle(PruneHibernationEvents $prune): int
    {
        $this->components->info(sprintf('Pruned %d hibernation events.', $prune->handle()));

        return self::SUCCESS;
    }
}
