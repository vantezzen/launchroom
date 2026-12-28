<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\ReplacementPlanItemData;
use App\Data\Servers\ReplacementSource;
use App\Data\Servers\ReplacementSourceData;
use App\Data\Storage\DataSize;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\Storage\StorageSizeSource;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Backups\BackupSubjects;
use App\Services\Backups\PointInTimeRecovery;
use App\Services\Storage\DataSizes;

/**
 * What lived on a dead server (docs/14 §5.3): every service instance with a
 * placement or a volume there. Stateful ones (their volume is on it) are
 * restored on the replacement: a Postgres with a usable archive to its
 * newest archived change (docs/14 §10), everything else from its latest
 * successful backup. The others are re-placed. Used by the wizard (preview)
 * and ReplaceServer.
 *
 * @phpstan-type PlanEntry array{instance: ServiceInstance, stateful: bool, restore: ReplacementSource|null, fallback: ReplacementSource|null, reason: string|null, archiveReason: string|null}
 */
final readonly class ServerReplacementPlan
{
    public function __construct(
        private PointInTimeRecovery $pointInTime,
    ) {}

    /**
     * @param  Server|null  $new  the replacement; null while none is chosen
     * @return list<PlanEntry>
     */
    public function for(Server $server, ?Server $new = null): array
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
        $refusal = $new instanceof Server ? PointInTimeRecovery::replayRefusal($server, $new) : null;

        foreach ($instances as $instance) {
            $stateful = $instance->volumes->contains(static fn (Volume $volume): bool => $volume->server_id === $server->id);
            [$backup, $reason] = $stateful ? self::latestBackup($instance) : [null, null];
            $newest = $stateful ? $this->newestPoint($instance, $server, $backup) : null;

            if ($newest instanceof ReplacementSource && $refusal !== null) {
                $newest = $refusal;
            }

            $restore = $newest instanceof ReplacementSource ? $newest : $backup;

            $plan[] = [
                'instance' => $instance,
                'stateful' => $stateful,
                'restore' => $restore,
                'fallback' => $newest instanceof ReplacementSource ? $backup : null,
                'reason' => $restore instanceof ReplacementSource ? null : $reason,
                'archiveReason' => is_string($newest) ? $newest : null,
            ];
        }

        return $plan;
    }

    /**
     * The newest archived change of a database with point-in-time recovery,
     * why it can't be used, or null when that is off.
     */
    private function newestPoint(ServiceInstance $instance, Server $server, ?ReplacementSource $backup): ReplacementSource|string|null
    {
        $point = $this->pointInTime->newestPoint($instance, $server->last_seen_at);

        if (! is_array($point)) {
            return $point;
        }

        if ($point['completeTo'] === null && $backup?->restoresTo?->gt($point['to']) === true) {
            return 'Archiving stopped before the latest backup was made.';
        }

        return new ReplacementSource(
            BackupSubject::BaseBackup,
            (string) $point['base']->snapshot_id,
            $point['to'],
            sizes: self::databaseSize($instance, $point['base']),
            completeTo: $point['completeTo'],
            destinationId: $point['base']->destination_id,
        );
    }

    /**
     * The latest successful backup of a stateful instance: a database dump,
     * or one snapshot per volume (all must exist).
     *
     * @return array{ReplacementSource|null, string|null}
     */
    public static function latestBackup(ServiceInstance $instance): array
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
            ->with('destination')
            ->latest('finished_at')
            ->orderByDesc('id')
            ->get();
        // What a successful restore replaced (an empty database, for one) isn't
        // the latest state any more: only used when there is nothing else.
        $replaced = RestoreRun::query()->where('target_service_instance_id', $instance->id)->where('status', RestoreRunStatus::Succeeded->value)->whereNotNull('safety_backup_run_id')->pluck('safety_backup_run_id')->all();
        $runs = $runs->sortBy(static fn (BackupRun $run): bool => in_array($run->id, $replaced, true));

        if ($subject === BackupSubject::Database) {
            $run = $runs->first();

            return $run instanceof BackupRun && $run->snapshot_id !== null
                ? [new ReplacementSource($subject, $run->snapshot_id, $run->finished_at?->toImmutable(), sizes: self::databaseSize($instance, $run), destinationId: self::destination($run)), null]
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

        return [new ReplacementSource($subject, (string) reset($volumes), $oldest, $volumes, $sizes), null];
    }

    /** Where $run is stored, unless that storage was removed from launchroom since. */
    private static function destination(BackupRun $run): ?int
    {
        return $run->destination->trashed() ? null : $run->destination_id;
    }

    /**
     * @return array<string, DataSize> on the database's own volume
     */
    private static function databaseSize(ServiceInstance $instance, BackupRun $run): array
    {
        $volume = $instance->volumes->sortBy('id')->first();

        return $volume instanceof Volume ? [$volume->public_id => DataSizes::backup($run)] : [];
    }

    /**
     * @param  list<PlanEntry>  $plan
     * @return list<string> public ids of the services with a backup
     */
    public static function restorable(array $plan): array
    {
        return array_values(array_map(static fn (array $entry): string => $entry['instance']->public_id, array_filter($plan, static fn (array $entry): bool => $entry['stateful'] && $entry['restore'] !== null)));
    }

    /**
     * The plan as the replace page and the recovery checklist show it.
     *
     * @param  list<PlanEntry>  $plan
     * @return list<ReplacementPlanItemData>
     */
    public static function items(array $plan): array
    {
        return array_map(static fn (array $entry): ReplacementPlanItemData => new ReplacementPlanItemData(
            $entry['instance']->public_id,
            ServicesOnServer::label($entry['instance']),
            $entry['stateful'],
            $entry['restore'] instanceof ReplacementSource ? ReplacementSourceData::fromSource($entry['restore']) : null,
            $entry['fallback'] instanceof ReplacementSource ? ReplacementSourceData::fromSource($entry['fallback']) : null,
            $entry['reason'],
            $entry['archiveReason'],
        ), $plan);
    }

    /**
     * What each volume on the new server gets: its backup when the service
     * is in $restore, nothing otherwise.
     *
     * @param  list<PlanEntry>  $plan
     * @param  list<string>  $restore
     * @return array<string, DataSize> by the volume's public id
     */
    public static function sizes(array $plan, array $restore): array
    {
        $out = [];

        foreach ($plan as $entry) {
            foreach ($entry['instance']->volumes as $volume) {
                $out[$volume->public_id] = (in_array($entry['instance']->public_id, $restore, true) ? $entry['restore']?->sizes[$volume->public_id] ?? null : null)
                    ?? new DataSize(source: StorageSizeSource::Empty);
            }
        }

        return $out;
    }
}
