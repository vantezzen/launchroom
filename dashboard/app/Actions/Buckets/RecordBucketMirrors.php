<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Data\Protocol\V1\BucketMirrorStatus;
use App\Enums\Buckets\BucketMirrorState;
use App\Enums\Buckets\BucketStandbyStatus;
use App\Events\CanvasChanged;
use App\Events\NodeStateInvalidated;
use App\Models\Buckets\BucketStandby;
use App\Models\Server;
use App\Services\NodeStates\BucketStandbys;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Report.bucketMirrors of the primary's server (D160): how far each standby
 * copy is behind. Only a copy whose bucket runs on the reporting server is
 * updated (a server reports on its own mirrors only).
 *
 * - copying → active once a pass completed (`lastSyncedAt`);
 * - rejoining → active once the reclaim step finished after the failover
 *   and a pass completed since; the reclaim flag goes and the primary's
 *   server renders without it;
 * - the guard's start is kept while it holds deletions back; a confirmation
 *   ends once a pass completed after it without the guard.
 */
final readonly class RecordBucketMirrors
{
    /**
     * @param  list<BucketMirrorStatus>  $statuses
     */
    public function handle(Server $server, array $statuses): void
    {
        if ($statuses === []) {
            return;
        }

        $byId = [];

        foreach ($statuses as $status) {
            $byId[$status->id] = $status;
        }

        $render = false;

        DB::transaction(function () use ($server, $byId, &$render): void {
            $standbys = BucketStandby::query()
                ->where('team_id', $server->team_id)
                ->whereHas('serviceInstance', static fn (Builder $query) => $query->whereIn('public_id', array_keys($byId)))
                ->with(['serviceInstance.environment'])
                ->lockForUpdate()
                ->get();

            foreach ($standbys as $standby) {
                $status = $byId[$standby->serviceInstance->public_id];

                if (BucketStandbys::primaryPlacement($standby->serviceInstance)?->server_id !== $server->id) {
                    continue;
                }

                $render = $this->apply($standby, $status) || $render;
            }
        });

        if ($render) {
            NodeStateInvalidated::servers([$server->id]);
        }
    }

    /** @return bool whether the primary's server must render again */
    private function apply(BucketStandby $standby, BucketMirrorStatus $status): bool
    {
        $synced = $this->time($status->lastSyncedAt);
        $failing = $status->state === BucketMirrorState::Failing;
        $render = false;
        $before = [$standby->status, $standby->guard_since !== null, $standby->error];

        $standby->forceFill([
            'last_pass_at' => $this->time($status->lastPassAt) ?? $standby->last_pass_at,
            'last_synced_at' => $synced ?? $standby->last_synced_at,
            'objects' => $status->objects,
            'bytes' => $status->bytes,
            'objects_behind' => $status->objectsBehind,
            'bytes_behind' => $status->bytesBehind,
            'pending_deletes' => $status->pendingDeletes,
            'guard_since' => $status->guard ? ($standby->guard_since ?? now()) : null,
            'error' => $failing ? mb_substr($status->error ?? 'The last sync failed.', 0, 1024) : null,
            'error_since' => $failing ? ($this->time($status->errorSince) ?? $standby->error_since ?? now()) : null,
            'reported_at' => now(),
        ]);

        if ($standby->approved_at !== null && ! $status->guard && $synced instanceof CarbonImmutable && $synced->greaterThan($standby->approved_at)) {
            $standby->forceFill(['approved_deletes' => null, 'approved_at' => null]);
            $render = true;
        }

        if ($standby->status === BucketStandbyStatus::Copying && $synced instanceof CarbonImmutable) {
            $standby->transitionTo(BucketStandbyStatus::Active);
        } elseif ($standby->status === BucketStandbyStatus::Rejoining && $this->rejoined($standby, $status, $synced)) {
            $standby->reclaim = false;
            $standby->transitionTo(BucketStandbyStatus::Active);
            $render = true;
        } else {
            $standby->save();

            if ($before !== [$standby->status, $standby->guard_since !== null, $standby->error]) {
                event(new CanvasChanged($standby->serviceInstance->environment->public_id));
            }
        }

        return $render;
    }

    private function rejoined(BucketStandby $standby, BucketMirrorStatus $status, ?CarbonImmutable $synced): bool
    {
        $since = $standby->failed_over_at;
        $reclaimed = $this->time($status->reclaimedAt);

        return $since !== null && $reclaimed instanceof CarbonImmutable && $synced instanceof CarbonImmutable
            && $reclaimed->greaterThanOrEqualTo($since) && $synced->greaterThan($since);
    }

    private function time(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value);
    }
}
