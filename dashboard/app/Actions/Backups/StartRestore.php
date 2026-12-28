<?php

declare(strict_types=1);

namespace App\Actions\Backups;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Deployments\DeployEnvironment;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Services\DatabaseSource;
use App\Data\Specs\ChangeItem;
use App\Data\Storage\DataSize;
use App\Data\Storage\StoragePlaceData;
use App\Data\Variables\VariableTargetRow;
use App\Enums\AuditAction;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\BackupDestination;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\Backups\WalArchive;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Transfers\DataCopyRun;
use App\Models\User;
use App\Models\Variable;
use App\Models\Volume;
use App\Queries\CurrentEnvironmentSpec;
use App\Services\Backups\BackupSubjects;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Backups\PointInTimeRecovery;
use App\Services\Backups\RestorePlan;
use App\Services\Backups\SnapshotCache;
use App\Services\Backups\SnapshotTags;
use App\Services\Environments\EnvironmentIntentCopier;
use App\Services\Projects\ServiceProvisioner;
use App\Services\Storage\DataSizes;
use App\Services\Storage\VolumePlaces;
use App\Services\Variables\VariableStore;
use App\Support\Changes\SpecDiff;
use App\Support\Protocol\Grammar;
use App\Support\Slug;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Starts a database or volume restore (docs/14 §5.1).
 *
 * - **new_service** (default, safe): adds `<name>-restored-<date>` to the
 *   source's environment only (databases: same engine and version; services
 *   with volumes: same source, settings, variables and volume mount paths),
 *   deploys it when nothing else is staged there (otherwise it waits,
 *   staged, for the next Deploy), and restores into it once it runs.
 * - **in_place** (destructive): the user types the service's name to
 *   confirm; a safety snapshot is taken first, and the restore starts only
 *   after it succeeded. Volume restores stop the service while the volume is
 *   replaced (its workloads leave the desired state) and start it again after.
 *
 * The rest happens in {@see AdvanceRestores} (scheduler tick).
 */
final readonly class StartRestore
{
    public function __construct(
        private ServiceProvisioner $provisioner,
        private StartDatabaseBackup $backup,
        private StartVolumeBackup $volumeBackup,
        private EnvironmentIntentCopier $copier,
        private VariableStore $variables,
        private CurrentEnvironmentSpec $currentSpec,
        private DeployEnvironment $deploy,
        private SnapshotCache $snapshots,
        private RecordAuditEvent $audit,
        private PointInTimeRecovery $pointInTime,
        private RestorePlan $plan,
    ) {}

    /**
     * Restores a Postgres database to a point in time (docs/14 §10.3): the
     * newest base backup finished at or before $at, replayed with the
     * archived WAL up to $at (null: as far as the archive goes). As a new
     * service or in place, with the same confirmation and safety snapshot
     * as any other restore; {@see AdvanceRestores} runs it once the target
     * is held.
     */
    private function pointInTime(ServiceInstance $source, ?CarbonImmutable $at, RestoreMode $mode, ?string $confirmation, User $user, AuditActor $actor, ?string $storage, bool $confirmed): RestoreRun
    {
        $source->loadMissing(['service', 'environment.project', 'volumes']);
        $archive = WalArchive::query()->where('service_instance_id', $source->id)->first();

        if (! $archive instanceof WalArchive || ! $this->pointInTime->supports($source)) {
            throw DomainRuleViolation::on('pointInTime', 'Point-in-time recovery is not set up for this database.');
        }

        $window = $this->pointInTime->window($archive);

        if ($window === null) {
            throw DomainRuleViolation::on('pointInTime', 'No base backup has finished yet, so there is no point in time to restore to.');
        }

        if ($at instanceof CarbonImmutable && ($at->lt($window[0]) || $at->gt(now()->addMinute()))) {
            throw DomainRuleViolation::on('pointInTime', 'Pick a time between '.$window[0]->toDayDateTimeString().' UTC and now.');
        }

        $base = $this->pointInTime->baseFor($source, $at);

        if (! $base instanceof BackupRun || $base->snapshot_id === null) {
            throw DomainRuleViolation::on('pointInTime', 'No base backup was finished by then. Pick a later time.');
        }

        if (RestoreRun::query()->where('source_service_instance_id', $source->id)->whereIn('status', RestoreRunStatus::nonTerminal())->exists()) {
            throw DomainRuleViolation::conflict('A restore of this service is already in progress.');
        }

        if ($mode === RestoreMode::InPlace && DataCopyRun::openInto($source->id)) {
            throw DomainRuleViolation::conflict('A copy from another environment into this service is running. Restore once it has finished.');
        }

        $moving = $mode === RestoreMode::InPlace ? StorageMove::blocks($source->id, 'Restore') : null;

        if ($moving !== null) {
            throw DomainRuleViolation::conflict($moving);
        }

        $changing = $mode === RestoreMode::InPlace ? DatabasePasswordRun::blocks($source->id, 'Restore') : null;

        if ($changing !== null) {
            throw DomainRuleViolation::conflict($changing);
        }

        if ($mode === RestoreMode::InPlace && DatabaseUpgradeRun::workingOn($source->id)) {
            throw DomainRuleViolation::conflict('This database is being upgraded. Restore once the upgrade has finished.');
        }

        $destination = $archive->destination()->firstOrFail();
        $deployEnvironment = null;

        if ($mode === RestoreMode::InPlace) {
            if ($confirmation === null || ! hash_equals($source->service->slug, $confirmation)) {
                throw DomainRuleViolation::on('confirmation', "Type {$source->service->slug} to confirm. Restoring into this service replaces its data.");
            }

            $volume = RestorePlan::volume($source);
            $this->assertRuns($source, $volume);

            $run = DB::transaction(function () use ($source, $volume, $base, $destination, $at, $user, $actor, $storage, $confirmed): RestoreRun {
                $place = $this->place($source, $volume, DataSizes::backup($base), $storage, $confirmed);
                $safety = RestorePlan::lost($volume) ? null : $this->backup->handle($source, BackupReason::PreRestore, $user, $actor);
                $run = new RestoreRun([
                    'team_id' => $source->team_id,
                    'destination_id' => $destination->id,
                    'snapshot_id' => $base->snapshot_id,
                    'source_service_instance_id' => $source->id,
                    'target_service_instance_id' => $source->id,
                    'mode' => RestoreMode::InPlace,
                    'subject' => BackupSubject::BaseBackup,
                    'volume_id' => $volume?->id,
                    'actor_id' => $user->id,
                    'point_in_time' => $at,
                    ...$place,
                ]);
                $run->status = $safety instanceof BackupRun ? RestoreRunStatus::WaitingForSafetyBackup : RestoreRunStatus::WaitingForTarget;
                $run->safety_backup_run_id = $safety?->id;
                $run->save();

                return $run;
            });
        } else {
            [$run, $deployEnvironment] = $this->asNewService($source, (string) $base->snapshot_id, $destination, $user, null, DataSizes::backup($base), $storage, $confirmed);
            $volume = Volume::query()->where('service_instance_id', $run->target_service_instance_id)->whereNull('removed_at')->orderBy('id')->first();
            $run->forceFill(['subject' => BackupSubject::BaseBackup, 'volume_id' => $volume?->id, 'point_in_time' => $at])->save();
        }

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::RestoreStarted,
            actor: $actor,
            teamId: $source->team_id,
            subjectType: 'service',
            subjectId: $source->service->public_id,
            meta: ['restore' => $run->public_id, 'mode' => $mode->value, 'snapshot' => substr((string) $base->snapshot_id, 0, 16), 'pointInTime' => $at?->toIso8601ZuluString() ?? 'latest', 'environment' => $source->environment->public_id],
        ));

        if ($deployEnvironment instanceof Environment) {
            try {
                $this->deploy->handle($deployEnvironment, $user, $actor, 'Restore '.$source->service->name.' to '.($at instanceof CarbonImmutable ? $at->toDateTimeString().' UTC' : 'its newest point').' into a new service');
            } catch (DomainRuleViolation) {
                // Stays staged: the restore waits until the next Deploy starts it.
            }
        }

        return $run;
    }

    /**
     * @param  string|null  $storage  `own` or a storage's public id; null: where the data is, or any server's built-in disk for a new service
     * @param  bool  $confirmed  agreed to the plan's warnings
     * @param  bool  $pointInTime  restore to $at (null: the newest point) from base backup + WAL instead of $snapshotId
     */
    public function handle(ServiceInstance $source, string $snapshotId, RestoreMode $mode, ?string $confirmation, User $user, AuditActor $actor, bool $pointInTime = false, ?CarbonImmutable $at = null, ?string $storage = null, bool $confirmed = false): RestoreRun
    {
        if ($pointInTime) {
            return $this->pointInTime($source, $at, $mode, $confirmation, $user, $actor, $storage, $confirmed);
        }

        if (preg_match(Grammar::SNAPSHOT_ID, $snapshotId) !== 1) {
            throw DomainRuleViolation::on('snapshot', 'Pick a snapshot from the list.');
        }

        $source->loadMissing(['service', 'environment.project', 'volumes']);
        $subject = BackupSubjects::for($source);

        if ($subject === BackupSubject::Database && ! DatabaseWorkloads::source($source) instanceof DatabaseSource) {
            $subject = null;
        }

        if (! $subject instanceof BackupSubject) {
            throw DomainRuleViolation::on('service', 'Only databases and services with volumes can be restored.');
        }

        $database = DatabaseWorkloads::source($source);
        $serving = DatabaseWorkloads::servingPlacement($source);
        $unsupported = $subject === BackupSubject::Database && $database instanceof DatabaseSource && $serving instanceof Placement
            ? DatabaseWorkloads::unsupportedBy($database, $serving->server, 'restore')
            : null;

        if ($unsupported !== null) {
            throw DomainRuleViolation::on('daemon', $unsupported);
        }

        [$snapshotId, $volumeId] = $this->knownSnapshot($source, $snapshotId, $subject);
        $destination = BackupDestination::forService($source);

        if (! $destination instanceof BackupDestination) {
            throw DomainRuleViolation::on('destination', 'This service has no backup destination.');
        }

        if (RestoreRun::query()->where('source_service_instance_id', $source->id)->whereIn('status', RestoreRunStatus::nonTerminal())->exists()) {
            throw DomainRuleViolation::conflict('A restore of this service is already in progress.');
        }

        if ($mode === RestoreMode::InPlace && DataCopyRun::openInto($source->id)) {
            throw DomainRuleViolation::conflict('A copy from another environment into this service is running. Restore once it has finished.');
        }

        $moving = $mode === RestoreMode::InPlace ? StorageMove::blocks($source->id, 'Restore') : null;

        if ($moving !== null) {
            throw DomainRuleViolation::conflict($moving);
        }

        $changing = $mode === RestoreMode::InPlace ? DatabasePasswordRun::blocks($source->id, 'Restore') : null;

        if ($changing !== null) {
            throw DomainRuleViolation::conflict($changing);
        }

        if ($mode === RestoreMode::InPlace && DatabaseUpgradeRun::workingOn($source->id)) {
            throw DomainRuleViolation::conflict('This database is being upgraded. Restore once the upgrade has finished.');
        }

        $volume = null;

        if ($subject === BackupSubject::Volume) {
            $volume = $source->volumes->firstWhere('public_id', $volumeId);

            if (! $volume instanceof Volume) {
                throw DomainRuleViolation::on('snapshot', 'The volume this snapshot was taken of no longer belongs to this service.');
            }
        }

        $size = $this->plan->size($source, $snapshotId, $subject);
        [$run, $deployEnvironment] = $mode === RestoreMode::InPlace
            ? [$this->inPlace($source, $snapshotId, $destination, $confirmation, $user, $actor, $volume, $size, $storage, $confirmed), null]
            : $this->asNewService($source, $snapshotId, $destination, $user, $volume, $size, $storage, $confirmed);

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::RestoreStarted,
            actor: $actor,
            teamId: $source->team_id,
            subjectType: 'service',
            subjectId: $source->service->public_id,
            meta: ['restore' => $run->public_id, 'mode' => $mode->value, 'snapshot' => substr($snapshotId, 0, 16), 'environment' => $source->environment->public_id],
        ));

        if ($deployEnvironment instanceof Environment) {
            try {
                $this->deploy->handle($deployEnvironment, $user, $actor, 'Restore backup '.substr($snapshotId, 0, 8).' into a new service');
            } catch (DomainRuleViolation) {
                // Stays staged: the restore waits until the next Deploy starts it.
            }
        }

        return $run;
    }

    /**
     * The snapshot must be one of this service's: a recorded run or a
     * listing from the repository (filtered by its tags). Resolves short ids
     * and, for volume snapshots, the volume (vol_…) it was taken of.
     *
     * @return array{string, string|null}
     */
    private function knownSnapshot(ServiceInstance $source, string $snapshotId, BackupSubject $subject): array
    {
        $run = BackupRun::query()
            ->where('service_instance_id', $source->id)
            ->where('subject', $subject->value)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->where('snapshot_id', 'like', $snapshotId.'%')
            ->with('volume')
            ->first();

        if ($run instanceof BackupRun && $run->snapshot_id !== null) {
            return [$run->snapshot_id, $run->volume?->public_id];
        }

        foreach ($this->snapshots->forInstance($source)['snapshots'] ?? [] as $snapshot) {
            if (str_starts_with($snapshot['id'], $snapshotId) && SnapshotTags::value($snapshot['tags'], 'kind') === $subject->tag()) {
                return [$snapshot['id'], SnapshotTags::value($snapshot['tags'], 'volume')];
            }
        }

        throw DomainRuleViolation::on('snapshot', 'This snapshot is not a backup of this service. Refresh the snapshot list and pick one from it.');
    }

    private function inPlace(ServiceInstance $source, string $snapshotId, BackupDestination $destination, ?string $confirmation, User $user, AuditActor $actor, ?Volume $volume, DataSize $size, ?string $storage, bool $confirmed): RestoreRun
    {
        if ($confirmation === null || ! hash_equals($source->service->slug, $confirmation)) {
            throw DomainRuleViolation::on('confirmation', "Type {$source->service->slug} to confirm. Restoring into this service replaces its data.");
        }

        $replaced = $volume ?? RestorePlan::volume($source);

        if (! $volume instanceof Volume) {
            $this->assertRuns($source, $replaced);
        }

        return DB::transaction(function () use ($source, $snapshotId, $destination, $user, $actor, $volume, $replaced, $size, $storage, $confirmed): RestoreRun {
            $place = $this->place($source, $replaced, $size, $storage, $confirmed);
            $safety = RestorePlan::lost($replaced) ? null : ($volume instanceof Volume
                ? $this->volumeBackup->handle($source, $volume, BackupReason::PreRestore, $user, $actor)
                : $this->backup->handle($source, BackupReason::PreRestore, $user, $actor));

            $run = new RestoreRun([
                'team_id' => $source->team_id,
                'destination_id' => $destination->id,
                'snapshot_id' => $snapshotId,
                'source_service_instance_id' => $source->id,
                'target_service_instance_id' => $source->id,
                'mode' => RestoreMode::InPlace,
                'subject' => $volume instanceof Volume ? BackupSubject::Volume : BackupSubject::Database,
                'volume_id' => $volume?->id,
                'actor_id' => $user->id,
                ...$place,
            ]);
            $run->status = $safety instanceof BackupRun ? RestoreRunStatus::WaitingForSafetyBackup : RestoreRunStatus::WaitingForTarget;
            $run->safety_backup_run_id = $safety?->id;
            $run->save();

            return $run;
        });
    }

    /** A restore into a database runs inside it. One whose disk is gone gets a new place first. */
    private function assertRuns(ServiceInstance $source, ?Volume $volume): void
    {
        if (! RestorePlan::lost($volume) && ! DatabaseWorkloads::servingPlacement($source) instanceof Placement) {
            throw DomainRuleViolation::on('service', 'This database isn’t running. Deploy it, or restore as a new service instead.');
        }
    }

    /**
     * Plans a restore into $source again, under its server's lock, before
     * anything is backed up, stopped or emptied (D170).
     *
     * @return array{expected_bytes?: int|null, storage_choice?: string|null}
     */
    private function place(ServiceInstance $source, ?Volume $volume, DataSize $size, ?string $storage, bool $confirmed): array
    {
        $on = $volume?->taskServer();

        if (! $volume instanceof Volume || ! $on instanceof Server) {
            return ['expected_bytes' => $size->bytes];
        }

        if ($volume->onSeveralServers() && RestorePlan::elsewhere($volume, $storage)) {
            throw DomainRuleViolation::on('storage', 'Several servers use this data, so it is restored in the same place. Turn off use by several servers to pick another storage.');
        }

        $server = Server::query()->whereKey($on->id)->lock(Server::ROW_LOCK)->firstOrFail();
        $this->plan->assertFits($this->plan->inPlace($source, $volume, $server, $size, $storage ?? VolumePlaces::key($volume)), $confirmed);

        return ['expected_bytes' => $size->bytes, 'storage_choice' => RestorePlan::elsewhere($volume, $storage) ? $storage : null];
    }

    /**
     * Plans a restore as a new service: on the chosen storage, or on the
     * only server's built-in disk. With several servers and no choice the deploy
     * picks one with room.
     */
    private function assertNewFits(ServiceInstance $source, DataSize $size, ?string $storage, bool $confirmed): void
    {
        $place = VolumePlaces::storage($source->team_id, $storage);
        $server = $place instanceof Storage ? $place->servers()->with('server')->first()?->server : RestorePlan::onlyServer($source->team_id);

        if ($server instanceof Server) {
            $server = Server::query()->whereKey($server->id)->lock(Server::ROW_LOCK)->firstOrFail();
            $this->plan->assertFits($this->plan->asNew($source, $server, $size, null, $place->public_id ?? StoragePlaceData::OWN), $confirmed);
        }
    }

    /**
     * @return array{RestoreRun, Environment|null} the run and the environment to deploy now (if nothing else is staged there)
     */
    private function asNewService(ServiceInstance $source, string $snapshotId, BackupDestination $destination, User $user, ?Volume $volume, DataSize $size, ?string $storage, bool $confirmed): array
    {
        return DB::transaction(function () use ($source, $snapshotId, $destination, $user, $volume, $size, $storage, $confirmed): array {
            $this->assertNewFits($source, $size, $storage, $confirmed);
            $environment = Environment::query()->whereKey($source->environment_id)->with('project', 'lastAppliedRevision')->lockForUpdate()->firstOrFail();
            $project = $environment->project;
            $original = $source->service;

            /** @var list<string> $taken */
            $taken = $project->services()->pluck('slug')->all();
            $name = mb_substr($original->name, 0, 40).'-restored-'.now()->format('Y-m-d');
            $slug = Slug::unique(Slug::from($name, 'restored'), [...$taken, ...Slug::RESERVED]);

            $service = Service::query()->create([
                'team_id' => $project->team_id,
                'project_id' => $project->id,
                'slug' => $slug,
                'name' => $name,
                'kind' => $original->kind,
                'parent_service_id' => $original->parent_service_id,
                'source' => $original->source,
                'icon' => $original->icon,
            ]);

            // Only in this environment: a restored copy is an inspection
            // target, not a new service for every environment.
            $targetVolume = null;

            if ($volume instanceof Volume) {
                // Same settings, variables and volume mount paths; the volume starts empty.
                $target = $this->provisioner->provision($service, $environment, $source, actor: $user);
                $this->copyVariables($source, $service, $environment, $user);

                foreach ($source->volumes as $sourceVolume) {
                    $this->copier->addVolume($target, $sourceVolume->mount_path, $sourceVolume->backup_consistency, $storage);
                }

                $targetVolume = Volume::query()->where('service_instance_id', $target->id)->where('mount_path', $volume->mount_path)->whereNull('removed_at')->firstOrFail();
            } else {
                $target = $this->provisioner->provision($service, $environment, actor: $user, storage: $storage);
            }

            $run = new RestoreRun([
                'team_id' => $source->team_id,
                'destination_id' => $destination->id,
                'snapshot_id' => $snapshotId,
                'source_service_instance_id' => $source->id,
                'target_service_instance_id' => $target->id,
                'mode' => RestoreMode::NewService,
                'subject' => $targetVolume instanceof Volume ? BackupSubject::Volume : BackupSubject::Database,
                'volume_id' => $targetVolume?->id,
                'actor_id' => $user->id,
                'expected_bytes' => $size->bytes,
            ]);
            $run->status = RestoreRunStatus::WaitingForTarget;
            $run->save();

            $changes = SpecDiff::between($environment->lastAppliedRevision?->spec, $this->currentSpec->get($environment));
            $onlyThisService = array_all($changes->items, static fn (ChangeItem $item): bool => $item->serviceId === $service->public_id);

            return [$run, $onlyThisService ? $environment : null];
        });
    }

    /**
     * The original's own variables that apply to this environment, as rows
     * of the copy (connection variables stay with the original).
     */
    private function copyVariables(ServiceInstance $source, Service $copy, Environment $environment, User $user): void
    {
        $environment->loadMissing('project');
        $variables = Variable::query()
            ->where('service_id', $source->service_id)
            ->whereNull('connection_id')
            ->whereHas('targets', static fn (Builder $query) => $query->where('environment_id', $environment->id))
            ->orderBy('id')
            ->get();

        foreach ($variables as $variable) {
            $this->variables->copy(
                $environment->project,
                $copy,
                $variable->key,
                $this->variables->plaintext($environment->project, $variable),
                $variable->type,
                [VariableTargetRow::environment($environment->id)],
                $variable->exposure_override,
                actor: $user,
            );
        }
    }
}
