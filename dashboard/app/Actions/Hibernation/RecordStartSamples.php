<?php

declare(strict_types=1);

namespace App\Actions\Hibernation;

use App\Data\Protocol\V1\WorkloadEvent;
use App\Enums\DeploymentTrigger;
use App\Enums\Hibernation\HibernationState;
use App\Enums\Hibernation\StartSampleSource;
use App\Enums\WorkloadEventKind;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Hibernation\WorkloadStartSample;
use App\Models\Placement;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Start-to-ready samples from container lifecycle events (docs/24 §3.4): a
 * `started` event is remembered for an hour; the workload's first
 * `health_passing` after it stores the time between as a sample (source
 * `deploy` while its deployment rolls out, else `restart`). Starts during
 * a wake are left out: the group's `woke` event measures them.
 */
final readonly class RecordStartSamples
{
    /**
     * @param  list<WorkloadEvent>  $events
     */
    public function handle(Server $server, array $events): void
    {
        $relevant = array_values(array_filter($events, static fn (WorkloadEvent $event): bool => in_array($event->kind, [WorkloadEventKind::Started, WorkloadEventKind::HealthPassing], true)));

        if ($relevant === []) {
            return;
        }

        usort($relevant, static fn (WorkloadEvent $a, WorkloadEvent $b): int => $a->seq <=> $b->seq);

        foreach ($relevant as $event) {
            $key = "hibernation:started:{$server->id}:{$event->workload}";

            if ($event->kind === WorkloadEventKind::Started) {
                Cache::put($key, $event->at, now()->addHour());

                continue;
            }

            $started = Cache::pull($key);

            if (! is_string($started)) {
                continue;
            }

            $startedAt = CarbonImmutable::parse($started);
            $readyMs = (int) max(0, round($startedAt->diffInMilliseconds(CarbonImmutable::parse($event->at))));
            $placement = Placement::query()->where('server_id', $server->id)->where('workload_id', $event->workload)->with(['deployment', 'serviceInstance'])->first();

            if (! $placement instanceof Placement || $this->waking($server, $placement)) {
                continue;
            }

            $deployment = $placement->deployment;
            $source = $deployment->trigger === DeploymentTrigger::Restart || $placement->serviceInstance->active_deployment_id === $deployment->id
                ? StartSampleSource::Restart
                : StartSampleSource::Deploy;

            WorkloadStartSample::query()->insertOrIgnore([
                'service_instance_id' => $placement->service_instance_id,
                'workload_id' => $event->workload,
                'started_at' => $startedAt,
                'ready_ms' => $readyMs,
                'source' => $source->value,
            ]);
            WorkloadStartSample::keepNewest($placement->service_instance_id);
        }
    }

    private function waking(Server $server, Placement $placement): bool
    {
        return HibernationGroup::query()
            ->where('server_id', $server->id)
            ->whereIn('key', [$placement->serviceInstance->public_id, $placement->serviceInstance->environment()->value('public_id')])
            ->where('state', HibernationState::Waking->value)
            ->exists();
    }
}
