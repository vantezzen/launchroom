<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Servers\DeviceData;
use App\Data\Storage\StorageMoveData;
use App\Data\Storage\StorageMoveVolumeData;
use App\Enums\Storage\StorageMoveStatus;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Models\Storage\VolumeCopy;
use App\Models\User;
use App\Support\Links;
use App\Support\Storage\StorageWords;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Gate;

/** Moves of service data between storages, as the interface shows them (D170). */
final readonly class StorageMoves
{
    /** A finished move stays on its service this long, or as long as its old copy. */
    private const int SHOW_DAYS = 7;

    private const array WITH = ['serviceInstance.service', 'serviceInstance.environment.project', 'server', 'toStorage.servers', 'volumes.volume', 'volumes.fromStorage'];

    public function __construct(
        private StorageCopies $copies,
    ) {}

    /**
     * The open moves of a team, optionally only those to or from a storage or a server's built-in disk ($on).
     *
     * @return list<StorageMoveData>
     */
    public function open(int $teamId, User $user, Storage|Server|null $on = null): array
    {
        $storage = $on instanceof Storage ? $on->id : null;
        $moves = StorageMove::query()
            ->where('team_id', $teamId)
            ->whereIn('status', StorageMoveStatus::open())
            ->when($on instanceof Server, static fn (EloquentBuilder $query) => $query->where('server_id', $on?->id))
            ->when($on !== null, static fn (EloquentBuilder $query) => $query->where(static fn (Builder $either) => $either
                ->where('to_storage_id', $storage)
                ->orWhereExists(static fn (Builder $from) => $from->selectRaw('1')->from('storage_move_volumes')->whereColumn('storage_move_volumes.storage_move_id', 'storage_moves.id')->where('from_storage_id', $storage))))
            ->with(self::WITH)
            ->orderBy('id')
            ->get();

        return array_values($moves->map(fn (StorageMove $move): StorageMoveData => $this->data($move, $user))->all());
    }

    /** The service's open move, or its last one while it still says something. */
    public function latest(int $instanceId, User $user): ?StorageMoveData
    {
        $move = StorageMove::query()->where('service_instance_id', $instanceId)->with(self::WITH)->latest('id')->first();

        if (! $move instanceof StorageMove) {
            return null;
        }

        $data = $this->data($move, $user);
        $recent = $move->finished_at === null || $move->finished_at->gt(now()->subDays(self::SHOW_DAYS));

        return match (true) {
            ! $move->status->isTerminal() => $data,
            $move->status === StorageMoveStatus::Succeeded => $data->copies !== [] ? $data : null,
            // Says that it worked; after that there is nothing to do about it.
            $move->status === StorageMoveStatus::Cancelled => $move->finished_at?->gt(now()->subHour()) === true ? $data : null,
            default => $recent ? $data : null,
        };
    }

    private function data(StorageMove $move, User $user): StorageMoveData
    {
        $own = "{$move->server->name}’s built-in disk";
        $first = $move->volumes->first()?->fromStorage;
        $done = 0;
        $total = 0;

        foreach ($move->volumes as $row) {
            $rowTotal = max(1, $row->total_bytes ?? $row->source_bytes ?? 1);
            $total += $rowTotal;
            $done += self::rowDone($move, $row) ? $rowTotal : min($rowTotal, $row->copied_bytes ?? 0);
        }

        $seen = $move->toStorage?->seenBy($move->server_id);

        return new StorageMoveData(
            id: $move->public_id,
            instanceId: $move->serviceInstance->public_id,
            service: $move->serviceInstance->service->name,
            href: Links::serviceSettings($move->serviceInstance, 'volumes'),
            status: $move->status,
            server: $move->server->name,
            device: DeviceData::fromServer($move->server),
            from: $first->name ?? $own,
            fromType: ServiceStoragePlan::type($first),
            to: $move->toStorage->name ?? $own,
            toType: ServiceStoragePlan::type($move->toStorage),
            volumes: array_values($move->volumes->map(static fn (StorageMoveVolume $row): StorageMoveVolumeData => new StorageMoveVolumeData(
                $row->volume->mount_path, $row->fromStorage->name ?? $own, $row->source_bytes, $row->copied_bytes, $row->total_bytes, self::rowDone($move, $row),
            ))->all()),
            percent: in_array($move->status, [StorageMoveStatus::Copying, StorageMoveStatus::Finishing], true) && $done > 0 ? (int) floor(min(99, 100 * $done / max(1, $total))) : null,
            cancelling: $move->cancel_requested_at !== null && ! $move->status->isTerminal(),
            message: $move->message,
            startedAt: $move->created_at,
            stoppedAt: $move->stopping_since,
            finishedAt: $move->finished_at,
            downtimeSeconds: $move->status === StorageMoveStatus::Succeeded && $move->stopping_since !== null && $move->finished_at !== null ? (int) $move->stopping_since->diffInSeconds($move->finished_at) : null,
            estimatedDowntimeSeconds: $move->switched_at === null && ! $move->status->isTerminal() ? $move->estimated_downtime_seconds : null,
            changedBytes: $move->estimated_downtime_seconds === null ? null : array_sum(array_map(static fn (StorageMoveVolume $volume): int => $volume->pass_copied_bytes ?? 0, array_values($move->volumes->all()))),
            copies: $this->copies->data(VolumeCopy::query()->where('storage_move_id', $move->id)->listed()->with(['storage', 'server', 'volume.server', 'volume.storage.servers'])->orderBy('id')->get()),
            canCancel: $move->status->cancellable() && $move->cancel_requested_at === null && Gate::forUser($user)->allows('cancel', $move),
            canConfirm: $move->status === StorageMoveStatus::Waiting && $move->cancel_requested_at === null && Gate::forUser($user)->allows('confirmDowntime', $move),
            canGoBack: $move->status === StorageMoveStatus::Unhealthy && Gate::forUser($user)->allows('goBack', $move),
            lost: $move->status === StorageMoveStatus::Succeeded && $seen?->state !== null ? StorageWords::state($seen->state, $move->toStorage->name ?? $own, $move->server->name, $move->toStorage->isNetwork()) : null,
            toId: $move->toStorage?->public_id,
        );
    }

    private static function rowDone(StorageMove $move, StorageMoveVolume $row): bool
    {
        return $move->status === StorageMoveStatus::Finishing ? $row->verified_at !== null : $row->caught_up_at !== null;
    }
}
