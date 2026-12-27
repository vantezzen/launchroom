<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Data\Services\DatabaseSource;
use App\Data\Specs\VolumeSpec;
use App\Enums\DeploymentStatus;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Services\Environments\EnvironmentRevisions;
use App\Services\Volumes\VolumeRetirements;
use App\Support\Databases\UpgradedSpec;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * The row changes of an upgrade's switch and of a roll back (D148,
 * docs/14 §15), inside the caller's transaction:
 *
 * - the service instance's volume: the new one stops being pending and
 *   the old one is retired (kept until the window ends) at the switch; the
 *   old one comes back and the new one is removed at a roll back;
 * - its major version: the instance's own (`database_version`); when it
 *   moves past the service's, the service follows and the other
 *   environments keep the version their data has;
 * - the environment's applied revision, so nothing shows as a staged change.
 */
final readonly class UpgradeSwitch
{
    public function __construct(
        private VolumeRetirements $retirements,
    ) {}

    /** The switch to the new version: old volume retired, new volume the service's. */
    public function toNew(DatabaseUpgradeRun $run): void
    {
        $instance = ServiceInstance::query()->whereKey($run->service_instance_id)->with(['service', 'environment.project'])->lockForUpdate()->firstOrFail();
        $new = Volume::query()->whereKey($run->new_volume_id)->first() ?? throw new RuntimeException('The new volume is gone.');
        $old = Volume::query()->where('service_instance_id', $instance->id)->where('public_id', $run->old_volume_public_id)->first();
        $retainUntil = now()->addHours(config()->integer('launchroom.database_upgrades.retention_hours'));

        if ($old instanceof Volume) {
            $this->retireOld($run, $instance, $old, $retainUntil);
        }

        $new->forceFill(['pending_at' => null, 'removed_at' => null])->save();
        $this->pin($instance, $run->to_version);
        $this->applyRevision($instance, $run->to_version, new VolumeSpec($new->public_id, $new->mount_path), "{$instance->service->name} upgraded to {$run->engine->label()} {$run->to_version}", $run->actor_id);
        $run->forceFill(['retain_until' => $retainUntil]);

        // A deploy started meanwhile was made for the old version and volume.
        $queued = Deployment::query()
            ->where('service_instance_id', $instance->id)
            ->where('status', DeploymentStatus::Queued->value)
            ->whereKeyNot((int) $run->target_deployment_id)
            ->lockForUpdate()
            ->get();

        foreach ($queued as $deployment) {
            $deployment->forceFill(['superseded_by_id' => $run->target_deployment_id]);
            $deployment->transitionTo(DeploymentStatus::Superseded);
        }
    }

    /**
     * The roll back: the old volume (kept as $retirement) is the service's
     * again, the new one is removed (retired once nothing mounts it).
     */
    public function toOld(DatabaseUpgradeRun $run, VolumeRetirement $retirement): void
    {
        $instance = ServiceInstance::query()->whereKey($run->service_instance_id)->with(['service', 'environment.project'])->lockForUpdate()->firstOrFail();
        // The new volume leaves first: both may use the same mount path.
        Volume::query()->whereKey($run->new_volume_id)->update(['removed_at' => now()]);

        $old = new Volume;
        $old->forceFill([
            'public_id' => $retirement->volume_public_id,
            'team_id' => $instance->team_id,
            'service_instance_id' => $instance->id,
            'mount_path' => $retirement->mount_path,
            'server_id' => $retirement->server_id,
            'storage_id' => $retirement->storage_id,
            'docker_name' => $retirement->docker_name === Volume::dockerNameOf($retirement->volume_public_id) ? null : $retirement->docker_name,
        ])->save();
        $retirement->delete();

        $this->pin($instance, $run->from_version);
        $this->applyRevision($instance, $run->from_version, new VolumeSpec($old->public_id, $old->mount_path), "{$instance->service->name} rolled back to {$run->engine->label()} {$run->from_version}", $run->actor_id);
    }

    /** A roll back that failed: the new version and volume stay the service's. */
    public function backToNew(DatabaseUpgradeRun $run): void
    {
        $instance = ServiceInstance::query()->whereKey($run->service_instance_id)->with(['service', 'environment.project'])->lockForUpdate()->firstOrFail();
        $new = Volume::query()->whereKey($run->new_volume_id)->first() ?? throw new RuntimeException('The new volume is gone.');
        $old = Volume::query()->where('service_instance_id', $instance->id)->where('public_id', $run->old_volume_public_id)->first();

        if ($old instanceof Volume) {
            $this->retireOld($run, $instance, $old, $run->retain_until ?? now());
        }

        $new->forceFill(['removed_at' => null])->save();
        $this->pin($instance, $run->to_version);
        $this->applyRevision($instance, $run->to_version, new VolumeSpec($new->public_id, $new->mount_path), "{$instance->service->name} stays on {$run->engine->label()} {$run->to_version}", $run->actor_id);
    }

    /**
     * The old volume leaves the service but stays on its server until the
     * window ends; its final backup is the safety backup (none: nothing
     * more to wait for).
     */
    private function retireOld(DatabaseUpgradeRun $run, ServiceInstance $instance, Volume $old, CarbonInterface $until): void
    {
        $snapshot = $run->safety_snapshot_id;
        $this->retirements->retire(new Collection([$instance]), 'database_upgraded', $snapshot === null ? [] : [$old->id => $snapshot], overridden: $snapshot === null, only: [$old->id], retainUntil: $until);
        $old->delete();
    }

    /**
     * $instance runs $version from now on. When that is newer than its
     * service's, the service moves to it (new environments and previews
     * start there) and the other environments that have data keep theirs.
     */
    private function pin(ServiceInstance $instance, string $version): void
    {
        $service = Service::query()->whereKey($instance->service_id)->lockForUpdate()->firstOrFail();
        $source = $service->source;

        if (! $source instanceof DatabaseSource) {
            throw new RuntimeException('Only databases have major versions.');
        }

        if (version_compare($version, $source->version, '>')) {
            $others = ServiceInstance::query()->where('service_id', $service->id)->whereKeyNot($instance->id)->whereNull('database_version')->get();

            foreach ($others as $other) {
                $hasData = $other->active_deployment_id !== null || Volume::query()->where('service_instance_id', $other->id)->whereNotNull('server_id')->exists();

                if ($hasData) {
                    $other->forceFill(['database_version' => $source->version])->save();
                }
            }

            $service->source = new DatabaseSource($source->engine, $version, $source->flavour);
            $service->save();
            ServiceInstance::query()->where('service_id', $service->id)->where('database_version', $version)->update(['database_version' => null]);
            $source = $service->source;
        }

        $instance->forceFill(['database_version' => $version === $source->version ? null : $version])->save();
        $instance->setRelation('service', $service);
    }

    private function applyRevision(ServiceInstance $instance, string $version, VolumeSpec $volume, string $message, ?int $actorId): void
    {
        $environment = Environment::query()->whereKey($instance->environment_id)->with('lastAppliedRevision')->lockForUpdate()->firstOrFail();
        $spec = $environment->lastAppliedRevision->spec ?? throw new RuntimeException('The environment has no applied revision.');
        $source = $instance->service->source;

        if (! $source instanceof DatabaseSource) {
            throw new RuntimeException('Only databases have major versions.');
        }

        EnvironmentRevisions::apply($environment, UpgradedSpec::of($spec, $instance->service->public_id, new DatabaseSource($source->engine, $version, $source->flavour), $volume), $message, $actorId);
    }
}
