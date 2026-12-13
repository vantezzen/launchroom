<?php

declare(strict_types=1);

namespace App\Models\Databases;

use App\Broadcasting\ServiceActivityTopic;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Events\Broadcasts\ServiceActivityChanged;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One major version upgrade of a managed database (D148, docs/14 §15):
 * the new version starts next to the old one on a new volume, the apps
 * stop, launchroomd copies and verifies the data, the service switches to
 * the new version and volume, and the old volume stays until
 * `retain_until` for a roll back. Every step's time is recorded, so the
 * run continues where it was after a restart (AdvanceDatabaseUpgrades).
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $service_instance_id
 * @property int|null $server_id the server that holds both volumes
 * @property DatabaseEngine $engine
 * @property DatabaseFlavour|null $flavour
 * @property string $from_version
 * @property string $to_version
 * @property DatabaseUpgradeStatus $status
 * @property string $old_volume_public_id the volume of the old version (its row is retired at the switch)
 * @property string $old_volume_mount_path
 * @property int|null $new_volume_id
 * @property int|null $old_deployment_id the deployment that ran the old version
 * @property int|null $target_deployment_id the staged deployment of the new version
 * @property int|null $rollback_deployment_id the old version started again
 * @property int|null $copy_task_id the db_import task with the workload source
 * @property list<int>|null $safety_run_ids
 * @property string|null $safety_snapshot_id
 * @property string|null $safety_note why there is no safety backup
 * @property int|null $size_bytes the old volume's size when the upgrade started
 * @property int|null $estimate_seconds how long the apps were expected to stop
 * @property array<string, mixed>|null $result what the copy reported (tables, rows, databases, jobs, durationMs, warnings)
 * @property Carbon|null $backed_up_at
 * @property Carbon|null $target_ready_at
 * @property Carbon|null $holding_since
 * @property Carbon|null $copy_started_at
 * @property Carbon|null $copied_at
 * @property Carbon|null $old_stopping_since
 * @property Carbon|null $switched_at
 * @property Carbon|null $retain_until
 * @property Carbon|null $rolled_back_at
 * @property Carbon|null $finished_at
 * @property string|null $error
 * @property int|null $actor_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ServiceInstance $serviceInstance
 * @property-read Server|null $server
 * @property-read Volume|null $newVolume
 * @property-read Deployment|null $oldDeployment
 * @property-read Deployment|null $targetDeployment
 * @property-read Deployment|null $rollbackDeployment
 * @property-read DaemonTask|null $copyTask
 * @property-read User|null $actor
 */
#[Fillable(['team_id', 'service_instance_id', 'server_id', 'engine', 'flavour', 'from_version', 'to_version', 'old_volume_public_id', 'old_volume_mount_path', 'old_deployment_id', 'size_bytes', 'estimate_seconds', 'actor_id'])]
final class DatabaseUpgradeRun extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @use HasStatusTransitions<DatabaseUpgradeStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'preparing',
    ];

    public static function publicIdPrefix(): string
    {
        return 'dbu';
    }

    /**
     * The upgrade of the instance that is still open (working, or within
     * its roll back window), if any.
     */
    public static function openFor(int $instanceId): ?self
    {
        return self::query()
            ->where('service_instance_id', $instanceId)
            ->whereIn('status', array_map(static fn (DatabaseUpgradeStatus $status): string => $status->value, DatabaseUpgradeStatus::open()))
            ->latest('id')
            ->first();
    }

    /** Whether an upgrade of the instance is working towards its switch (imports, restores and copies wait). */
    public static function workingOn(int $instanceId): bool
    {
        return self::query()
            ->where('service_instance_id', $instanceId)
            ->whereIn('status', [DatabaseUpgradeStatus::Preparing->value, DatabaseUpgradeStatus::Holding->value, DatabaseUpgradeStatus::Copying->value, DatabaseUpgradeStatus::Switching->value, DatabaseUpgradeStatus::RollingBack->value])
            ->exists();
    }

    /**
     * @param  DatabaseUpgradeStatus  $from
     * @param  DatabaseUpgradeStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        if ($to === DatabaseUpgradeStatus::Failed || $to === DatabaseUpgradeStatus::Cancelled) {
            $this->forceFill(['finished_at' => now(), 'error' => $note]);
        }

        if ($to === DatabaseUpgradeStatus::Succeeded && $from === DatabaseUpgradeStatus::Switching) {
            $this->forceFill(['finished_at' => now()]);
        }

        // A roll back that failed keeps the new version: the note says why.
        if ($to === DatabaseUpgradeStatus::Succeeded && $from === DatabaseUpgradeStatus::RollingBack) {
            $this->forceFill(['error' => $note]);
        }

        if ($to === DatabaseUpgradeStatus::RolledBack) {
            $this->forceFill(['rolled_back_at' => now(), 'error' => null]);
        }
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        ServiceActivityChanged::about($this->serviceInstance, ServiceActivityTopic::Upgrades);
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Volume, $this>
     */
    public function newVolume(): BelongsTo
    {
        return $this->belongsTo(Volume::class, 'new_volume_id');
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function oldDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'old_deployment_id');
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function targetDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'target_deployment_id');
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function rollbackDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'rollback_deployment_id');
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function copyTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class, 'copy_task_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'engine' => DatabaseEngine::class,
            'flavour' => DatabaseFlavour::class,
            'status' => DatabaseUpgradeStatus::class,
            'safety_run_ids' => 'array',
            'result' => 'array',
            'size_bytes' => 'integer',
            'estimate_seconds' => 'integer',
            'backed_up_at' => 'datetime',
            'target_ready_at' => 'datetime',
            'holding_since' => 'datetime',
            'copy_started_at' => 'datetime',
            'copied_at' => 'datetime',
            'old_stopping_since' => 'datetime',
            'switched_at' => 'datetime',
            'retain_until' => 'datetime',
            'rolled_back_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
