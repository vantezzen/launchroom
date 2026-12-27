<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Storage\DataSize;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Storage\StorageSizeSource;
use App\Models\Backups\BackupRun;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Backups\BackupSubjects;
use App\Services\Storage\DataSizes;
use Carbon\CarbonImmutable;

/**
 * What lived on a dead server (docs/14 §5.3): every service instance with a
 * placement or a volume there. Stateful ones (their volume is on it) are
 * restored on the replacement from their latest successful backup; the
 * others are re-placed. Used by the wizard (preview) and ReplaceServer.
 */
final class ServerReplacementPlan
{
    /**
     * @return list<array{instance: ServiceInstance, stateful: bool, restore: array{snapshot: string, takenAt: CarbonImmutable|null, subject: BackupSubject, volumes: array<int, string>, sizes: array<string, DataSize>}|null, reason: string|null}>
     */
    public function for(Server $server): array
    {
        /** @var list<int> $fromPlacements */
        $fromPlacements = Placement::query()->where('server_id', $server->id)->distinct()->pluck('service_instance_id')->all();
        /** @var list<int> $fromVolumes */
        $fromVolumes = Volume::query()->where('server_id', $server->id)->distinct()->pluck('service_instance_id')->all();

        // Removed services (staged removal deployed) are not brought back.
        $instances = ServiceInstance::query()
            ->whereKey(array_values(array_unique([...$fromPlacements, ...$fromVolumes])))
            ->where('team_id', $server->team_id)
            ->whereNull('removed_at')
            ->with(['service', 'environment.project', 'volumes.storage'])
            ->orderBy('id')
            ->get();

        $plan = [];

        foreach ($instances as $instance) {
            $stateful = $instance->volumes->contains(static fn (Volume $volume): bool => $volume->server_id === $server->id);
            [$restore, $reason] = $stateful ? $this->latestBackup($instance) : [null, null];

            $plan[] = ['instance' => $instance, 'stateful' => $stateful, 'restore' => $restore, 'reason' => $reason];
        }

        return $plan;
    }

    /**
     * The latest successful backup of a stateful instance: a database dump,
     * or one snapshot per volume (all must exist).
     *
     * @return array{0: array{snapshot: string, takenAt: CarbonImmutable|null, subject: BackupSubject, volumes: array<int, string>, sizes: array<string, DataSize>}|null, 1: string|null}
     */
    private function latestBackup(ServiceInstance $instance): array
    {
        $subject = BackupSubjects::for($instance);

        if (! $subject instanceof BackupSubject) {
            return [null, 'This service holds data but has no kind of backup launchroom can restore.'];
        }

        $runs = BackupRun::query()
            ->where('service_instance_id', $instance->id)
            ->where('subject', $subject->value)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->whereNotNull('snapshot_id')
            ->latest('finished_at')
            ->orderByDesc('id')
            ->get();

        if ($subject === BackupSubject::Database) {
            $run = $runs->first();

            return $run instanceof BackupRun && $run->snapshot_id !== null
                ? [['snapshot' => $run->snapshot_id, 'takenAt' => $run->finished_at?->toImmutable(), 'subject' => $subject, 'volumes' => [], 'sizes' => $this->databaseSize($instance, $run)], null]
                : [null, 'No backup exists: it starts empty.'];
        }

        $volumes = [];
        $sizes = [];
        $oldest = null;
        // Volumes whose backups are turned off start empty; the others are restored.
        $backedUp = $instance->volumes->filter(static fn (Volume $volume): bool => ! BackupSubjects::excluded($volume));

        if ($backedUp->isEmpty()) {
            return [null, 'Backups of its volumes are turned off: it starts empty.'];
        }

        foreach ($backedUp as $volume) {
            $run = $runs->first(static fn (BackupRun $run): bool => $run->volume_id === $volume->id);

            if (! $run instanceof BackupRun || $run->snapshot_id === null) {
                return [null, "No backup of the volume {$volume->mount_path} exists: it starts empty."];
            }

            $volumes[$volume->id] = $run->snapshot_id;
            $sizes[$volume->public_id] = DataSizes::backup($run);
            $taken = $run->finished_at?->toImmutable();
            $oldest = $oldest === null || ($taken !== null && $taken->lt($oldest)) ? $taken : $oldest;
        }

        return [['snapshot' => (string) reset($volumes), 'takenAt' => $oldest, 'subject' => $subject, 'volumes' => $volumes, 'sizes' => $sizes], null];
    }

    /**
     * @return array<string, DataSize> on the database's own volume
     */
    private function databaseSize(ServiceInstance $instance, BackupRun $run): array
    {
        $volume = $instance->volumes->sortBy('id')->first();

        return $volume instanceof Volume ? [$volume->public_id => DataSizes::backup($run)] : [];
    }

    /**
     * @param  list<array{instance: ServiceInstance, stateful: bool, restore: array{snapshot: string, takenAt: CarbonImmutable|null, subject: BackupSubject, volumes: array<int, string>, sizes: array<string, DataSize>}|null, reason: string|null}>  $plan
     * @return list<string> public ids of the services with a backup
     */
    public static function restorable(array $plan): array
    {
        return array_values(array_map(static fn (array $entry): string => $entry['instance']->public_id, array_filter($plan, static fn (array $entry): bool => $entry['stateful'] && $entry['restore'] !== null)));
    }

    /**
     * What each volume on the new server gets: its backup when the service
     * is in $restore, nothing otherwise.
     *
     * @param  list<array{instance: ServiceInstance, stateful: bool, restore: array{snapshot: string, takenAt: CarbonImmutable|null, subject: BackupSubject, volumes: array<int, string>, sizes: array<string, DataSize>}|null, reason: string|null}>  $plan
     * @param  list<string>  $restore
     * @return array<string, DataSize> by the volume's public id
     */
    public static function sizes(array $plan, array $restore): array
    {
        $out = [];

        foreach ($plan as $entry) {
            foreach ($entry['instance']->volumes as $volume) {
                $out[$volume->public_id] = (in_array($entry['instance']->public_id, $restore, true) ? $entry['restore']['sizes'][$volume->public_id] ?? null : null)
                    ?? new DataSize(source: StorageSizeSource::Empty);
            }
        }

        return $out;
    }
}
