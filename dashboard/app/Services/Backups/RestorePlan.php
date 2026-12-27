<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Data\Storage\DataSize;
use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanData;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StoragePlanRequest;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StoragePlanRefusal;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\BackupRun;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Storage\DataSizes;
use App\Services\Storage\StorageMovePlan;
use App\Services\Storage\StoragePlanner;
use App\Services\Storage\VolumePlaces;

/**
 * How big a restore is and where it can go (D170, contract §10): asked by
 * the restore dialog and again by StartRestore under the server's lock,
 * before anything is stopped, backed up or emptied.
 */
final readonly class RestorePlan
{
    public function __construct(
        private StoragePlanner $planner,
        private SnapshotCache $snapshots,
    ) {}

    /** What restoring the snapshot writes. */
    public function size(ServiceInstance $source, string $snapshotId, BackupSubject $subject): DataSize
    {
        $run = BackupRun::query()
            ->where('service_instance_id', $source->id)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->where('snapshot_id', 'like', $snapshotId.'%')
            ->first();

        if ($run instanceof BackupRun) {
            return DataSizes::backup($run);
        }

        $listed = array_find($this->snapshots->forInstance($source)['snapshots'] ?? [], static fn (array $snapshot): bool => str_starts_with($snapshot['id'], $snapshotId));

        return DataSizes::snapshot($subject, $listed['sizeBytes'] ?? null);
    }

    /** The id of the volume a snapshot was taken of; null for a database's dump. */
    public function snapshotVolume(ServiceInstance $source, string $snapshotId): ?string
    {
        $run = BackupRun::query()->where('service_instance_id', $source->id)->where('snapshot_id', 'like', $snapshotId.'%')->with('volume')->first();
        $listed = $run instanceof BackupRun ? null : array_find($this->snapshots->forInstance($source)['snapshots'] ?? [], static fn (array $snapshot): bool => str_starts_with($snapshot['id'], $snapshotId));

        return $run instanceof BackupRun ? $run->volume?->public_id : SnapshotTags::value($listed['tags'] ?? [], 'volume');
    }

    /** The volume a restore into $source replaces: the snapshot's, or a database's own. */
    public static function volume(ServiceInstance $source, ?string $volumeId = null): ?Volume
    {
        $source->loadMissing('volumes.storage');

        return $volumeId === null ? $source->volumes->sortBy('id')->first() : $source->volumes->firstWhere('public_id', $volumeId);
    }

    /** The disk with the volume's data isn't there, so nothing can be backed up or kept running before a restore. */
    public static function lost(?Volume $volume): bool
    {
        return $volume?->storage !== null && $volume->server_id !== null && $volume->storage->seenBy($volume->server_id)?->isReady() !== true;
    }

    /** A restore into the service: the disks of its server. $chosen null is where the data is now. */
    public function inPlace(ServiceInstance $source, Volume $volume, Server $server, DataSize $size, ?string $chosen = null): StoragePlanRequest
    {
        $source->loadMissing('service');
        $current = VolumePlaces::key($volume);

        return new StoragePlanRequest($server, StoragePlanPurpose::RestoreInPlace, [new StoragePlanItem(
            key: $volume->public_id,
            name: $source->service->name,
            kind: StorageMovePlan::kind($source->service->kind),
            bytes: $size->bytes,
            source: $size->source,
            atLeastBytes: $size->atLeastBytes,
            usedBefore: $current,
            chosen: $chosen,
            replacesBytes: DataSizes::live($source, [$volume])[$volume->public_id]->bytes ?? 0,
        )]);
    }

    /** A restore as a new service on $server. */
    public function asNew(ServiceInstance $source, Server $server, DataSize $size, ?string $usedBefore, ?string $chosen = null): StoragePlanRequest
    {
        $source->loadMissing('service');

        return new StoragePlanRequest($server, StoragePlanPurpose::RestoreAsNew, [new StoragePlanItem(
            key: 'new',
            name: $source->service->name,
            kind: StorageMovePlan::kind($source->service->kind),
            bytes: $size->bytes,
            source: $size->source,
            atLeastBytes: $size->atLeastBytes,
            usedBefore: $usedBefore,
            chosen: $chosen,
        )]);
    }

    /**
     * @throws DomainRuleViolation with the plan's own words
     */
    public function assertFits(StoragePlanRequest $request, bool $confirmed): StoragePlanData
    {
        $plan = $this->planner->plan($request);
        $refused = $plan->refused();

        if ($refused instanceof StoragePlanItemData) {
            throw DomainRuleViolation::on('storage', self::refusal($refused));
        }

        if ($plan->needsConfirmation && ! $confirmed) {
            throw DomainRuleViolation::on('confirmed', implode(' ', $plan->warningTexts()).' Confirm that you want to restore it anyway.');
        }

        return $plan;
    }

    public static function refusal(StoragePlanItemData $item): string
    {
        return $item->refusal === StoragePlanRefusal::SizeUnknown
            ? 'Nothing says how big this backup is, so it can’t replace the current data safely. Restore it as a new service.'
            : (string) $item->refusalText;
    }

    /** Whether $chosen puts the data somewhere else than it is. */
    public static function elsewhere(Volume $volume, ?string $chosen): bool
    {
        return $chosen !== null && $chosen !== '' && $chosen !== VolumePlaces::key($volume);
    }

    /** The only server a service without a choice can land on, or null. */
    public static function onlyServer(int $teamId): ?Server
    {
        $servers = Server::query()->where('team_id', $teamId)->approved()->limit(2)->get();

        return $servers->count() === 1 ? $servers->first() : null;
    }

    public static function own(?string $chosen): bool
    {
        return $chosen === null || $chosen === StoragePlaceData::OWN;
    }
}
