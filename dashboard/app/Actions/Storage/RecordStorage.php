<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Data\Protocol\V1\StorageReport;
use App\Data\Protocol\V1\StorageStatus as ReportedStorage;
use App\Data\Storage\FoundStoragesData;
use App\Enums\DaemonFeature;
use App\Enums\Storage\StorageStatus;
use App\Enums\Storage\StorageUnavailable;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Events\Broadcasts\StorageUpdated;
use App\Events\NodeStateInvalidated;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Jobs\Storage\StartFirstStorageTestJob;
use App\Models\Server;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use App\Services\Moves\HandoverServices;
use App\Services\Volumes\MountedVolumes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stores Report.storage of a server (D170, contract §3.5): the state and
 * sizes of its storages, and the other disks it sees. Runs inside
 * RecordReport's transaction with the server's row locked; a report without
 * the field changes nothing. Ids in it only match storages this server uses.
 */
final readonly class RecordStorage
{
    /** One usage sample per storage in this time, for the forecast. */
    private const int SAMPLE_MINUTES = 10;

    public function handle(Server $server, StorageReport $report): void
    {
        $rows = StorageServer::query()->where('server_id', $server->id)->with('storage')->orderBy('id')->lockForUpdate()->get();
        $changed = $this->recordServer($server, $report);

        if ($report->unavailable instanceof StorageUnavailable) {
            foreach ($rows as $row) {
                // The numbers stay as last known; nobody can say what state it is in.
                $row->forceFill(['state' => null, 'state_since' => null, 'reported_at' => now()])->save();
            }

            if ($changed) {
                StorageUpdated::team($server->team_id);
            }

            return;
        }

        $reported = [];

        foreach ($report->storages ?? [] as $status) {
            $reported[$status->id] = $status;
        }

        $moved = false;
        $released = null;

        foreach ($rows as $row) {
            $status = $reported[$row->storage->public_id] ?? null;

            if (! $status instanceof ReportedStorage) {
                // Detached: the server let go of it. A new one isn't in its state yet.
                if ($row->in_use && ($row->storage->status !== StorageStatus::Ready || in_array($row->storage->public_id, $released ??= HandoverServices::withheld($server->id)['storages'], true))) {
                    $row->forceFill(['in_use' => false, 'state' => null, 'state_since' => null, 'reported_at' => now()])->save();
                    StorageUpdated::about($row->storage);
                }

                continue;
            }

            if ($this->recordState($server, $row, $status)) {
                $moved = true;
                StorageUpdated::about($row->storage);
                // Its running services show it next to their status.
                $volumes = Volume::query()->where('storage_id', $row->storage_id)->onServer($server->id)->whereNull('removed_at')->get(['id', 'service_instance_id']);
                ServiceStatusChanged::forInstances([...$volumes->map(static fn (Volume $volume): int => $volume->service_instance_id)->all(), ...MountedVolumes::borrowersOf(array_values($volumes->map(static fn (Volume $volume): int => $volume->id)->all()))]);
            }

            $this->sample($row);

            // Reported as ready means the server has it in its state, so it can test it.
            if ($row->isReady() && $row->storage->first_test_due_at?->isPast() === true) {
                dispatch(new StartFirstStorageTestJob($row->storage_id));
            }
        }

        if ($changed) {
            StorageUpdated::team($server->team_id);
        }

        if ($moved) {
            // Requested deletions of old copies wait while a storage can't be read.
            NodeStateInvalidated::servers([$server->id]);
            dispatch(new AdvanceStorageMovesJob);
        }
    }

    /** @return bool whether what the page shows about the server changed */
    private function recordServer(Server $server, StorageReport $report): bool
    {
        $before = $server->storage_unavailable;
        $keys = static fn (?FoundStoragesData $found): string => json_encode(array_map(
            static fn ($item): array => [$item->kind, $item->device, $item->uuid, $item->mountPoint, $item->blocked, $item->marker?->storage],
            $found->items ?? [],
        ), JSON_THROW_ON_ERROR);
        $found = new FoundStoragesData($report->measuredAt, $report->found ?? []);
        $changed = $before !== $report->unavailable || $keys($server->found_storages) !== $keys($found);
        $server->forceFill(['storage_unavailable' => $report->unavailable, 'found_storages' => $found]);

        if ($before !== $report->unavailable) {
            NodeStateInvalidated::servers([$server->id]);
        }

        return $changed;
    }

    /** @return bool whether its state changed */
    private function recordState(Server $server, StorageServer $row, ReportedStorage $status): bool
    {
        $changed = $row->state !== $status->state || $row->in_use !== $status->inUse || $row->problem !== $status->problem || $row->moved_to !== $status->moved?->to || ($status->address !== null && $row->address !== $status->address);
        $row->forceFill([
            'state' => $status->state,
            'state_since' => CarbonImmutable::parse($status->since),
            'message' => $status->message,
            'in_use' => $status->inUse,
            'marker' => $status->marker,
            'address' => $status->address ?? $row->address,
            'address_since' => $status->addressSince === null ? $row->address_since : CarbonImmutable::parse($status->addressSince),
            'problem' => $status->problem,
            'moved_to' => $status->moved?->to,
            'reported_at' => now(),
            // Kept as last measured while the disk is away.
            'total_mb' => $status->totalMb ?? $row->total_mb,
            'free_mb' => $status->freeMb ?? $row->free_mb,
        ]);

        if ($status->folders !== null) {
            $row->forceFill([
                'folders' => $status->folders,
                'folders_measured_at' => $status->foldersMeasuredAt === null ? now() : CarbonImmutable::parse($status->foldersMeasuredAt),
            ]);
        }

        // A claim that is no longer there was given back, but only a storage that
        // can be read says so. A server that no longer knows claims doesn't clear them (StorageClaims::lost).
        if ($row->isReady() && ($status->claims !== null || $server->supportsDaemonFeature(DaemonFeature::StorageClaims))) {
            $row->forceFill(['claims' => $status->claims ?? []]);
        }

        $row->save();

        return $changed;
    }

    private function sample(StorageServer $row): void
    {
        if (! $row->isReady() || $row->total_mb === null || $row->free_mb === null || $row->total_mb <= 0) {
            return;
        }

        $at = CarbonImmutable::now()->startOfMinute();
        $at = $at->subMinutes($at->minute % self::SAMPLE_MINUTES);
        DB::table('storage_usage_samples')->upsert([[
            'storage_id' => $row->storage_id,
            'at' => $at->toIso8601String(),
            'used_mb' => max(0, $row->total_mb - $row->free_mb),
            'total_mb' => $row->total_mb,
        ]], ['storage_id', 'at'], ['used_mb', 'total_mb']);
    }
}
