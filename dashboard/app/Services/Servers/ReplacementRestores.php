<?php

declare(strict_types=1);

namespace App\Services\Servers;

use App\Data\Servers\ReplacedServiceData;
use App\Data\Storage\DataSize;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\ReplacedServiceKind;
use App\Enums\ReplacedServiceStatus;
use App\Enums\Storage\StoragePlanPurpose;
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
 */
final readonly class ReplacementRestores
{
    public function __construct(
        private StorageStep $step,
    ) {}

    /**
     * Plans where everything goes again, under both servers' locks.
     *
     * @param  list<array{instance: ServiceInstance, stateful: bool, restore: array{snapshot: string, takenAt: CarbonImmutable|null, subject: BackupSubject, volumes: array<int, string>, sizes: array<string, DataSize>}|null, reason: string|null}>  $plan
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
     * @param  list<array{instance: ServiceInstance, stateful: bool, restore: array{snapshot: string, takenAt: CarbonImmutable|null, subject: BackupSubject, volumes: array<int, string>, sizes: array<string, DataSize>}|null, reason: string|null}>  $plan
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

            if ($backup !== null && in_array($instance->public_id, $restore, true)) {
                $destination = BackupDestination::forService($instance);

                if ($destination instanceof BackupDestination) {
                    $targets = $backup['subject'] === BackupSubject::Volume ? $backup['volumes'] : [0 => $backup['snapshot']];

                    foreach ($targets as $volumeId => $snapshot) {
                        $run = new RestoreRun([
                            'team_id' => $instance->team_id,
                            'destination_id' => $destination->id,
                            'snapshot_id' => $snapshot,
                            'source_service_instance_id' => $instance->id,
                            'target_service_instance_id' => $instance->id,
                            'mode' => RestoreMode::InPlace,
                            'subject' => $backup['subject'],
                            'volume_id' => $volumeId === 0 ? null : $volumeId,
                            'server_replacement_id' => $replacement->id,
                            'expected_bytes' => $this->bytes($instance, $backup['sizes'], $volumeId),
                            'actor_id' => $user?->id,
                        ]);
                        $run->status = RestoreRunStatus::WaitingForTarget;
                        $run->save();
                        $runs[] = $run->public_id;
                    }

                    $restoreInfo = ['snapshot' => substr($backup['snapshot'], 0, 8), 'takenAt' => $backup['takenAt']?->toIso8601String()];
                }
            }

            $services[] = $this->entry($entry, ReplacedServiceStatus::Pending, $entry['stateful'] && $runs === [] ? ($entry['reason'] ?? 'Not restored: it starts empty.') : null, $restoreInfo, $runs);
        }

        return $services;
    }

    /**
     * @param  array{instance: ServiceInstance, stateful: bool}  $entry
     * @param  array{snapshot: string, takenAt: string|null}|null  $restore
     * @param  list<string>  $runs
     */
    private function entry(array $entry, ReplacedServiceStatus $status, ?string $message, ?array $restore = null, array $runs = []): ReplacedServiceData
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
