<?php

declare(strict_types=1);

namespace App\Services\Servers;

use App\Data\Servers\ReplacedServiceData;
use App\Data\Servers\ReplacementSource;
use App\Data\Storage\DataSize;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\ReplacedServiceKind;
use App\Enums\ReplacedServiceStatus;
use App\Enums\ServerReplacementStatus;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StorageSizeSource;
use App\Models\Backups\BackupDestination;
use App\Models\Backups\RestoreRun;
use App\Models\Server;
use App\Models\ServerReplacement;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use App\Queries\ServerReplacementPlan;
use App\Services\Storage\StorageStep;
use App\Services\Storage\StorageStepResult;
use App\Services\Storage\VolumePlaces;
use Carbon\CarbonImmutable;

/**
 * What Replace server does with the services of the old server, for the
 * replacement itself and for bringing back what it left out (docs/14 §5.3,
 * §19): where each volume goes, and the restores that fill it.
 *
 * @phpstan-import-type PlanEntry from ServerReplacementPlan
 */
final readonly class ReplacementRestores
{
    public function __construct(
        private StorageStep $step,
    ) {}

    /**
     * Plans where everything goes again, under both servers' locks.
     *
     * @param  list<PlanEntry>  $plan
     * @param  list<string>  $restore
     * @param  array<string, string>  $places
     */
    public function storage(Server $old, Server $new, array $plan, array $restore, array $places, bool $confirmed): StorageStepResult
    {
        $stateful = array_values(array_map(static fn (array $entry): ServiceInstance => $entry['instance'], array_filter($plan, static fn (array $entry): bool => $entry['stateful'])));
        $step = $this->step->plan($old, $new, StoragePlanPurpose::ReplaceServer, $stateful, ServerReplacementPlan::sizes($plan, $restore), $places);
        $step->assertReady($confirmed);

        return $step;
    }

    /** Points each volume at its place on the new server, except those left out. */
    public function point(Server $old, Server $new, StorageStepResult $step): void
    {
        foreach ($step->volumes as $volume) {
            $place = $step->place($volume);

            if ($place !== null) {
                VolumePlaces::point($volume, $new->id, VolumePlaces::storage($old->team_id, $place)?->id);
            }
        }
    }

    /**
     * @param  list<PlanEntry>  $plan
     * @param  list<string>  $restore
     * @return list<ReplacedServiceData>
     */
    public function services(ServerReplacement $replacement, array $plan, array $restore, StorageStepResult $step, ?User $user): array
    {
        $services = [];

        foreach ($plan as $entry) {
            $instance = $entry['instance'];
            $backup = $entry['restore'];
            $runs = [];
            $restoreInfo = null;

            if ($step->leavesOut($instance)) {
                $services[] = $this->entry($entry, ReplacedServiceStatus::LeftOut, null);

                continue;
            }

            if ($backup instanceof ReplacementSource && in_array($instance->public_id, $restore, true)) {
                $runs = $this->queue($replacement, $instance, $backup, $user);
                $restoreInfo = $runs === [] ? null : $this->info($backup);
            }

            $services[] = $this->entry($entry, ReplacedServiceStatus::Pending, $entry['stateful'] && $runs === [] ? ($entry['reason'] ?? 'Not restored: it starts empty.') : null, $restoreInfo, $runs, $runs === [] ? null : $this->confirmed($entry));
        }

        return $services;
    }

    /**
     * $old was itself taking over from another server and failed before it
     * was done: $new gets all of it now, so nothing of that run goes on.
     *
     * @return list<ReplacedServiceData> apps that still waited for their data and never ran on $old, so its own plan doesn't have them
     */
    public function supersede(Server $old, Server $new): array
    {
        $waiting = [];

        foreach (ServerReplacement::query()->where('new_server_id', $old->id)->where('status', ServerReplacementStatus::Running->value)->lockForUpdate()->get() as $replacement) {
            $note = "{$old->name} failed before everything was restored. {$new->name} takes over.";

            foreach (RestoreRun::query()->where('server_replacement_id', $replacement->id)->whereIn('status', RestoreRunStatus::nonTerminal())->lockForUpdate()->get() as $run) {
                $run->transitionTo(RestoreRunStatus::Failed, $note);
            }

            $services = array_values($replacement->services->items());

            foreach ($services as $index => $service) {
                if ($service->status->isDone()) {
                    continue;
                }

                $services[$index] = $service->changed(['status' => ReplacedServiceStatus::Failed, 'message' => $note]);

                if ($service->kind === ReplacedServiceKind::Stateless) {
                    $waiting[] = $service->changed(['status' => ReplacedServiceStatus::Pending, 'deployment' => null, 'message' => null]);
                }
            }

            $replacement->forceFill(['services' => $services]);
            $replacement->transitionTo(ServerReplacementStatus::Completed, $note);
        }

        return $waiting;
    }

    /**
     * Archived changes that can't be replayed, or that someone doesn't want
     * to wait for: the backup confirmed for that case is restored instead,
     * into an empty volume. What the replay left stays as an old copy until
     * someone deletes it. Null when there is no backup.
     */
    public function fallBack(ServerReplacement $replacement, ReplacedServiceData $service, RestoreRun $failed, string $message): ?ReplacedServiceData
    {
        $instance = $failed->target()->with(['service', 'environment.project', 'volumes.storage'])->first();
        $volume = $failed->volume;

        if (! $instance instanceof ServiceInstance || ! $volume instanceof Volume || $volume->server_id === null || $service->fallback === null) {
            return null;
        }

        ['snapshot' => $snapshot, 'takenAt' => $takenAt, 'destination' => $destination, 'bytes' => $bytes] = $service->fallback;
        $backup = new ReplacementSource(
            BackupSubject::Database,
            $snapshot,
            $takenAt === null ? null : CarbonImmutable::parse($takenAt),
            sizes: $bytes === null ? [] : [$volume->public_id => new DataSize($bytes, StorageSizeSource::Unknown)],
            destinationId: $destination,
        );
        $runs = $this->queue($replacement, $instance, $backup, $failed->actor, VolumePlaces::key($volume));

        return $runs === [] ? null : $service->changed([
            'status' => ReplacedServiceStatus::Restoring,
            'restore' => $this->info($backup),
            'restoreRuns' => $runs,
            'message' => $message,
        ]);
    }

    /**
     * One in-place restore per database or volume; each starts once the
     * service runs on the replacement.
     *
     * @param  string|null  $place  put the data in an empty volume there first
     * @return list<string> public ids of the runs
     */
    private function queue(ServerReplacement $replacement, ServiceInstance $instance, ReplacementSource $backup, ?User $user, ?string $place = null): array
    {
        $destination = $backup->destinationId ?? BackupDestination::forService($instance)?->id;

        if ($destination === null) {
            return [];
        }

        $runs = [];
        // A replay replaces the data volume itself, a dump is loaded into the running database.
        $targets = match ($backup->subject) {
            BackupSubject::Volume => $backup->volumes,
            BackupSubject::BaseBackup => [$instance->volumes->sortBy('id')->first()->id ?? 0 => $backup->snapshot],
            default => [0 => $backup->snapshot],
        };

        foreach ($targets as $volumeId => $snapshot) {
            $run = new RestoreRun([
                'team_id' => $instance->team_id,
                'destination_id' => $destination,
                'snapshot_id' => $snapshot,
                'source_service_instance_id' => $instance->id,
                'target_service_instance_id' => $instance->id,
                'mode' => RestoreMode::InPlace,
                'subject' => $backup->subject,
                'volume_id' => $volumeId === 0 ? null : $volumeId,
                'server_replacement_id' => $replacement->id,
                'expected_bytes' => $this->bytes($instance, $backup->sizes, $volumeId),
                'storage_choice' => $place,
                'actor_id' => $user?->id,
            ]);
            $run->status = RestoreRunStatus::WaitingForTarget;
            $run->save();
            $runs[] = $run->public_id;
        }

        return $runs;
    }

    /**
     * @param  PlanEntry  $entry
     * @return array{snapshot: string, takenAt: string|null, destination: int|null, bytes: int|null}|null
     */
    private function confirmed(array $entry): ?array
    {
        $backup = $entry['fallback'];

        return $backup instanceof ReplacementSource ? [
            'snapshot' => $backup->snapshot,
            'takenAt' => $backup->restoresTo?->toIso8601String(),
            'destination' => $backup->destinationId ?? BackupDestination::forService($entry['instance'])?->id,
            'bytes' => $this->bytes($entry['instance'], $backup->sizes, 0),
        ] : null;
    }

    /**
     * @return array{snapshot: string, takenAt: string|null, pointInTime: bool, restoredTo: string|null}
     */
    private function info(ReplacementSource $backup): array
    {
        return ['snapshot' => $backup->shortId(), 'takenAt' => $backup->restoresTo?->toIso8601String(), 'pointInTime' => $backup->pointInTime(), 'restoredTo' => null];
    }

    /**
     * @param  array{instance: ServiceInstance, stateful: bool}  $entry
     * @param  array{snapshot: string, takenAt: string|null, pointInTime: bool, restoredTo: string|null}|null  $restore
     * @param  list<string>  $runs
     * @param  array{snapshot: string, takenAt: string|null, destination: int|null, bytes: int|null}|null  $fallback
     */
    private function entry(array $entry, ReplacedServiceStatus $status, ?string $message, ?array $restore = null, array $runs = [], ?array $fallback = null): ReplacedServiceData
    {
        $instance = $entry['instance'];

        return new ReplacedServiceData(
            instance: $instance->public_id,
            service: $instance->service->public_id,
            name: "{$instance->service->name} ({$instance->environment->project->name} / {$instance->environment->name})",
            kind: $entry['stateful'] ? ReplacedServiceKind::Stateful : ReplacedServiceKind::Stateless,
            restore: $restore,
            restoreRuns: $runs,
            deployment: null,
            status: $status,
            message: $message,
            fallback: $fallback,
        );
    }

    /**
     * @param  array<string, DataSize>  $sizes
     * @param  int  $volumeId  0: the database's own volume
     */
    private function bytes(ServiceInstance $instance, array $sizes, int $volumeId): ?int
    {
        $volume = $volumeId === 0 ? $instance->volumes->sortBy('id')->first() : $instance->volumes->firstWhere('id', $volumeId);

        return $volume instanceof Volume ? ($sizes[$volume->public_id] ?? null)?->bytes : null;
    }
}
