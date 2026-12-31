<?php

declare(strict_types=1);

namespace App\Console\Commands\Scheduler;

use App\Services\Scheduling\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;

/**
 * What the scheduler container's healthcheck asks (deploy/control-plane/compose.yml;
 * images with alive.php answer it without Laravel, keep both in step): exit 0
 * while the schedule's heartbeat is under 3 minutes old. The container's
 * entrypoint records the first one with --starting, so a scheduler counts as
 * healthy before its first full minute.
 */
#[Signature('launchroom:scheduler:alive {--starting : Record a first heartbeat: the scheduler starts now}')]
#[Description('Exit 0 when the scheduler wrote its heartbeat in the last 3 minutes, else 1')]
final class SchedulerAliveCommand extends Command
{
    public function handle(SchedulerHeartbeat $heartbeat, Schedule $schedule): int
    {
        if ($this->option('starting')) {
            $heartbeat->beat($schedule);

            return self::SUCCESS;
        }

        if ($heartbeat->alive()) {
            return self::SUCCESS;
        }

        $beat = $heartbeat->last();
        $this->line($beat === null
            ? 'The scheduler has not written a heartbeat yet.'
            : 'The scheduler’s last heartbeat was '.(int) $beat['at']->diffInSeconds(CarbonImmutable::now(), true).' seconds ago.');

        return self::FAILURE;
    }
}
