<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\EventTakeover;
use App\Data\Protocol\V1\StorageClaim;
use App\Data\Protocol\V1\WorkloadEvent;
use App\Data\Protocol\V1\WorkloadStatus;
use App\Enums\AuditAction;
use App\Enums\ServerStatus;
use App\Enums\WorkloadEventReason;
use App\Enums\WorkloadPhase;
use App\Events\Broadcasts\StorageUpdated;
use App\Events\NodeStateInvalidated;
use App\Models\Moves\VolumeTakeover;
use App\Models\Server;
use App\Models\Storage\StorageServer;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Follows the data a person had taken from a server that was off (D170,
 * contract-2 §3.8): what the old server still ran, and when it let go.
 */
final readonly class RecordTakeovers
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  list<WorkloadStatus>|null  $workloads  null: an outdated report, only its events count
     * @param  list<WorkloadEvent>  $events
     */
    public function handle(Server $server, ?array $workloads, array $events): void
    {
        DB::transaction(function () use ($server, $workloads, $events): void {
            foreach ($events as $event) {
                if ($event->reason === WorkloadEventReason::TakenOver && $event->takeover instanceof EventTakeover) {
                    $this->stopped($server, $event, $event->takeover);
                }
            }

            if ($workloads === null) {
                return;
            }

            $running = array_map(static fn (WorkloadStatus $status): string => $status->id, array_values(array_filter($workloads, static fn (WorkloadStatus $status): bool => $status->phase === WorkloadPhase::Running)));

            foreach (VolumeTakeover::query()->open()->where('from_server_id', $server->id)->with('storage')->orderBy('id')->lockForUpdate()->get() as $takeover) {
                $runs = array_intersect($takeover->workloads, $running) !== [];

                if ($runs !== ($takeover->running_since !== null)) {
                    $takeover->forceFill(['running_since' => $runs ? now() : null])->save();
                    StorageUpdated::about($takeover->storage);
                }
            }

            $this->end($server);
        });
    }

    private function stopped(Server $server, WorkloadEvent $event, EventTakeover $by): void
    {
        $takeover = VolumeTakeover::query()
            ->where('team_id', $server->team_id)
            ->where('from_server_id', $server->id)
            ->whereHas('volume', static fn (Builder $volume) => $volume->where('public_id', $by->volume))
            ->with(['storage', 'move', 'serviceInstance.service'])
            ->latest('id')
            ->lockForUpdate()
            ->first();

        // Only what someone confirmed here, once.
        if (! $takeover instanceof VolumeTakeover || $takeover->stopped_at !== null) {
            return;
        }

        $takeover->forceFill(['stopped_at' => CarbonImmutable::parse($event->at), 'running_since' => null])->save();
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::StorageTakenOverStopped,
            actor: AuditActor::server($server),
            teamId: $server->team_id,
            subjectType: 'service',
            subjectId: $takeover->serviceInstance->service->public_id,
            meta: [
                'volume' => $by->volume,
                'server' => $server->public_id,
                'by' => $by->by,
                'epoch' => $by->epoch,
                'way' => $by->way->value,
                'stoppedAt' => $event->at,
                'confirmedAt' => $takeover->confirmed_at->toIso8601String(),
                'move' => $takeover->move?->public_id,
            ],
        ));
        StorageUpdated::about($takeover->storage);
    }

    /**
     * Over once the old server applied a state that names the takeover and
     * the new one no longer sees its claim. $server is either of the two.
     */
    private function end(Server $server): void
    {
        $open = VolumeTakeover::query()->open()
            ->where(static fn ($query) => $query->where('from_server_id', $server->id)->orWhereHas('volume', static fn ($volume) => $volume->where('server_id', $server->id)))
            ->with(['from', 'volume', 'storage'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($open as $takeover) {
            $from = $takeover->from;
            $owner = $takeover->volume->server_id;
            $seen = StorageServer::query()->where('storage_id', $takeover->storage_id)->where('server_id', $owner)->first();
            $let = $owner !== $from->id
                && $from->status === ServerStatus::Online
                && $from->last_report_at?->greaterThan($takeover->confirmed_at) === true
                && $from->observed_version >= $from->desired_version
                && $takeover->running_since === null
                && $seen?->isReady() === true
                && $seen->claims !== null
                && ! array_any($seen->claims->items(), static fn (StorageClaim $claim): bool => $claim->name === $takeover->volume->dockerName() && $claim->server === $from->public_id);

            if (! $let && $from->status !== ServerStatus::Revoked) {
                continue;
            }

            $takeover->forceFill(['ended_at' => now()])->save();
            NodeStateInvalidated::servers(array_values(array_filter([$from->id, $owner])));
            StorageUpdated::about($takeover->storage);
        }
    }
}
