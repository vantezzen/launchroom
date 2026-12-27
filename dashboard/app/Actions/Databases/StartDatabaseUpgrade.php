<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Backups\TakeSafetySnapshot;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Databases\StartDatabaseUpgradeInput;
use App\Data\Services\DatabaseSource;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VolumeSpec;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\AuditAction;
use App\Enums\Backups\BackupReason;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\UnresolvedReferences;
use App\Jobs\Databases\AdvanceDatabaseUpgradesJob;
use App\Models\Backups\BackupRun;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\DatabaseUpgrades;
use App\Services\Deployments\DeploymentFactory;
use App\Services\Environments\EnvironmentRevisions;
use App\Services\Variables\SpecVariableResolver;
use App\Support\Databases\UpgradedSpec;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Starts a major version upgrade of a database (D148, docs/14 §15), in one
 * transaction: checks it can go now (DatabaseUpgrades::refusal) and the
 * typed confirmation (the service's slug), starts the safety backup, adds
 * the new version's volume (pending until the switch, on the old volume's
 * server) and a staged deployment of the new version on it from the
 * environment's applied revision with only this database changed. The old
 * version keeps serving; AdvanceDatabaseUpgrades does the rest.
 */
final readonly class StartDatabaseUpgrade
{
    public function __construct(
        private DatabaseUpgrades $upgrades,
        private DatabaseEngines $engines,
        private TakeSafetySnapshot $safety,
        private SpecVariableResolver $resolver,
        private DeploymentFactory $factory,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, StartDatabaseUpgradeInput $input, User $user, AuditActor $actor): DatabaseUpgradeRun
    {
        $run = DB::transaction(function () use ($instance, $input, $user, $actor): DatabaseUpgradeRun {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment'])->lockForUpdate()->firstOrFail();
            $environment = Environment::query()->whereKey($instance->environment_id)->with(['project', 'lastAppliedRevision'])->lockForUpdate()->firstOrFail();

            Refusal::orThrow($this->upgrades->refusal($instance, $input->version) ?? true);

            if (! hash_equals($instance->service->slug, trim($input->confirmation))) {
                throw DomainRuleViolation::on('confirmation', "Type {$instance->service->slug} to confirm.");
            }

            $source = DatabaseWorkloads::source($instance) ?? throw DomainRuleViolation::on('service', 'Only databases can be upgraded.');
            $placement = DatabaseWorkloads::servingPlacement($instance);
            $oldVolume = $this->upgrades->volume($instance);
            $spec = $environment->lastAppliedRevision?->spec;

            if (! $placement instanceof Placement || ! $oldVolume instanceof Volume || $spec === null || ! $spec->service($instance->service->public_id) instanceof ServiceSpec) {
                throw DomainRuleViolation::on('service', "{$instance->service->name} isn’t running. Deploy it first, then upgrade it.");
            }

            $target = new DatabaseSource($source->engine, $input->version, $source->flavour);
            $bytes = $this->upgrades->sizeBytes($instance);

            $run = new DatabaseUpgradeRun([
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'server_id' => $placement->server_id,
                'engine' => $source->engine,
                'flavour' => $source->flavour,
                'from_version' => $source->version,
                'to_version' => $target->version,
                'old_volume_public_id' => $oldVolume->public_id,
                'old_volume_mount_path' => $oldVolume->mount_path,
                'old_deployment_id' => $instance->active_deployment_id,
                'size_bytes' => $bytes,
                'estimate_seconds' => DatabaseUpgrades::estimatedStopSeconds($bytes),
                'actor_id' => $user->id,
            ]);
            $run->save();

            // The new version's own volume, next to the old one on its server and storage.
            $newVolume = new Volume;
            $newVolume->forceFill([
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'mount_path' => $this->engines->for($source->engine)->volumeMountPath($target->version),
                'server_id' => $oldVolume->server_id,
                'storage_id' => $oldVolume->storage_id,
                'pending_at' => now(),
            ])->save();

            // The applied revision with only this database at the new version on the new volume.
            $upgraded = UpgradedSpec::of($spec, $instance->service->public_id, $target, new VolumeSpec($newVolume->public_id, $newVolume->mount_path));
            $service = $upgraded->service($instance->service->public_id) ?? throw DomainRuleViolation::on('service', 'The service is missing from the applied revision.');

            try {
                $env = $this->resolver->resolve($environment->project, $upgraded, $service);
            } catch (UnresolvedReferences $e) {
                throw $e->toDomainRuleViolation();
            }

            $revision = EnvironmentRevisions::append($environment, $upgraded, "Started {$target->label()} next to {$source->label()} for the upgrade of {$instance->service->name}", $user->id);
            $deployment = $this->factory->databaseUpgrade($environment->project, $instance, $revision, $service, $env, $user);

            $safety = $this->safety->handle($instance, BackupReason::PreUpgrade, $user, $actor);
            $run->forceFill([
                'new_volume_id' => $newVolume->id,
                'target_deployment_id' => $deployment->id,
                'safety_run_ids' => array_map(static fn (BackupRun $backup): int => $backup->id, $safety->runs),
                'safety_note' => $safety->runs === [] ? mb_substr($safety->skipped[0]->message ?? 'No safety backup was taken.', 0, 255) : null,
                'backed_up_at' => $safety->runs === [] ? now() : null,
            ])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DatabaseUpgradeStarted,
                actor: $actor,
                teamId: $instance->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: [
                    'upgrade' => $run->public_id,
                    'environment' => $environment->public_id,
                    'from' => $source->version,
                    'to' => $target->version,
                    'safetyBackup' => $safety->runs !== [],
                ],
            ));

            return $run;
        });

        dispatch(new AdvanceDatabaseUpgradesJob);

        return $run;
    }
}
