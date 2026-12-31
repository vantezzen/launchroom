<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\AppUpdates\UpdateWindowData;
use App\Data\Canvas\PlacementIssueData;
use App\Data\External\ExternalCheckData;
use App\Data\Scaling\ReplicaHintFinding;
use App\Data\Services\BuildSettings;
use App\Data\Services\DatabaseSource;
use App\Data\Services\DeploySettings;
use App\Data\Services\ScalingSettings;
use App\Data\Services\ServicePlanData;
use App\Data\Specs\ServiceSpec;
use App\Enums\AppUpdates\AutoUpdateMode;
use App\Enums\Buckets\StorageProvider;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\PreviewStrategy;
use App\Enums\Security\WafMode;
use App\Models\AppUpdates\AppUpdateCheck;
use App\Models\Buckets\BucketBacking;
use App\Models\Buckets\BucketStandby;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A service in an environment, holding its settings (docs/06 §1).
 *
 * @property int $id
 * @property string $public_id
 * @property int $environment_id
 * @property int $service_id
 * @property bool $enabled
 * @property string|null $branch_override
 * @property BuildSettings $build
 * @property DeploySettings $deploy
 * @property ScalingSettings $scaling
 * @property PreviewStrategy|null $preview_strategy
 * @property int|null $preview_clone_source_id "clone from another database" source (docs/06 §5)
 * @property list<string>|null $preview_sanitize_command argv run in the database image after a clone
 * @property int|null $active_deployment_id
 * @property ServicePlanData|null $plan latest plan preview
 * @property Carbon|null $removed_at
 * @property PlacementIssueData|null $placement_issue
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Environment $environment
 * @property-read Service $service
 * @property WafMode $waf_mode web firewall (docs/22 §6.2): blocks by default
 * @property int $waf_paranoia CRS paranoia level 1 or 2
 * @property int $waf_inspect_body_kib request body inspected by the firewall: 32, 128 or 1024 KiB
 * @property Carbon|null $waf_mode_changed_at
 * @property bool $security_updates automatic security fixes at build time (D140, docs/22 §5.7)
 * @property Carbon|null $stopped_at stopped in launchroom (D68): keeps its config, domains, volumes and deployments, runs nothing
 * @property int|null $stopped_by_id
 * @property Carbon|null $last_auto_rollback_at launchroom rolled it back by itself (at most once an hour, CheckProbation)
 * @property AutoUpdateMode $auto_update which updates launchroom installs by itself (docs/04 §14.3)
 * @property UpdateWindowData|null $auto_update_window when it may
 * @property HibernationMode|null $hibernation_mode lasting environments (docs/24 §2.1): null is off
 * @property int|null $hibernation_idle_minutes null is 30
 * @property Carbon|null $hibernation_scheduler_ack_at "Hibernate anyway, the scheduled jobs can wait" (docs/24 §3.2)
 * @property int|null $hibernation_scheduler_ack_by_id
 * @property list<string>|null $hibernation_scheduler_ack the scheduler libraries that were confirmed
 * @property Carbon|null $hibernation_recommendation_dismissed_at
 * @property ReplicaHintFinding|null $replica_hint the CPU-bound hint's last finding (D153, EvaluateReplicaHints)
 * @property Carbon|null $replica_hint_dismissed_at
 * @property-read Deployment|null $activeDeployment
 * @property string|null $database_version the major version this instance's data runs on when it differs from its service's (an upgrade in one environment, D148)
 * @property ExternalCheckData|null $external_check an external service's last check here (D159)
 * @property StorageProvider|null $storage_provider a Bucket service whose files live at this provider here and runs nothing on a server (D150); null: on this server
 * @property-read BucketBacking|null $bucketBacking
 * @property-read BucketStandby|null $bucketStandby
 */
#[Fillable(['team_id', 'environment_id', 'service_id', 'enabled', 'branch_override', 'build', 'deploy', 'scaling', 'preview_strategy', 'waf_mode', 'waf_paranoia', 'waf_inspect_body_kib'])]
final class ServiceInstance extends Model
{
    use BelongsToTeam, HasDataColumns, HasPublicId;

    /** @var array<string, mixed> */
    protected $attributes = [
        'enabled' => true,
        'build' => '{}',
        'deploy' => '{}',
        'scaling' => '{}',
        'waf_mode' => 'block',
        'waf_paranoia' => 1,
        'waf_inspect_body_kib' => 32,
        'auto_update' => 'off',
        'security_updates' => true,
    ];

    public static function publicIdPrefix(): string
    {
        return 'sin';
    }

    /**
     * The settings a copy of this instance in another environment takes
     * over (base environments, previews, promotions, bringing back a staged
     * removal; docs/06 §6.2, the firewall per docs/22 §6.2). Volumes,
     * domains and generated values are not settings: copies get fresh ones.
     *
     * @return array<string, mixed>
     */
    public function copyableSettings(): array
    {
        return [
            'enabled' => $this->enabled,
            'branch_override' => $this->branch_override,
            'build' => $this->build,
            'deploy' => $this->deploy,
            'scaling' => $this->scaling,
            'preview_strategy' => $this->preview_strategy,
            'waf_mode' => $this->waf_mode,
            'waf_paranoia' => $this->waf_paranoia,
            'waf_inspect_body_kib' => $this->waf_inspect_body_kib,
        ];
    }

    /** Hibernation's default idle time in minutes (docs/24 §2.1). */
    public const int HIBERNATION_IDLE_MINUTES = 30;

    public function hibernationMode(): HibernationMode
    {
        return $this->hibernation_mode ?? HibernationMode::Off;
    }

    public function hibernationIdleMinutes(): int
    {
        return $this->hibernation_idle_minutes ?? self::HIBERNATION_IDLE_MINUTES;
    }

    /**
     * Instances that are part of the current intent (not staged for removal).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->whereNull('removed_at');
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return HasOne<AppUpdateCheck, $this>
     */
    public function updateCheck(): HasOne
    {
        return $this->hasOne(AppUpdateCheck::class);
    }

    /**
     * Where its files live when a provider is involved (Bucket services, D150).
     *
     * @return HasOne<BucketBacking, $this>
     */
    public function bucketBacking(): HasOne
    {
        return $this->hasOne(BucketBacking::class);
    }

    /**
     * Its standby copy on another server (Bucket services, D160).
     *
     * @return HasOne<BucketStandby, $this>
     */
    public function bucketStandby(): HasOne
    {
        return $this->hasOne(BucketStandby::class);
    }

    /** A Bucket service whose files live at a provider here: nothing of it runs on a server (D150). */
    public function storedAtProvider(): bool
    {
        return $this->storage_provider !== null;
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function activeDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'active_deployment_id');
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function previewCloneSource(): BelongsTo
    {
        return $this->belongsTo(self::class, 'preview_clone_source_id');
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /**
     * @return HasMany<Domain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    /**
     * The volumes the service has now (staged removals left out).
     *
     * @return HasMany<Volume, $this>
     */
    public function volumes(): HasMany
    {
        // A volume pending for an upgrade's switch isn't the service's yet (D148).
        return $this->hasMany(Volume::class)->whereNull('removed_at')->whereNull('pending_at');
    }

    /**
     * The database this instance runs (D148): its service's engine and
     * flavour at the instance's own major version when an upgrade in this
     * environment moved it away from the service's. Null for other services.
     */
    public function databaseSource(): ?DatabaseSource
    {
        $source = $this->service->source;

        if (! $source instanceof DatabaseSource) {
            return null;
        }

        return $this->database_version === null || $this->database_version === $source->version
            ? $source
            : new DatabaseSource($source->engine, $this->database_version, $source->flavour);
    }

    /**
     * Every volume row, including staged removals that a running deployment
     * may still mount (NodeStates, retirement).
     *
     * @return HasMany<Volume, $this>
     */
    public function allVolumes(): HasMany
    {
        return $this->hasMany(Volume::class);
    }

    /**
     * Volumes of other services this service mounts too (shared volumes, D73).
     *
     * @return HasMany<VolumeMount, $this>
     */
    public function volumeMounts(): HasMany
    {
        return $this->hasMany(VolumeMount::class);
    }

    /**
     * The volumes it mounts: its own (staged removals left out) and shared
     * ones whose volume isn't removed (D73).
     *
     * @return Collection<int, Volume>
     */
    public function mountedVolumes(): Collection
    {
        $this->loadMissing(['volumes', 'volumeMounts.volume']);
        $shared = $this->volumeMounts
            ->map(static fn (VolumeMount $mount): Volume => $mount->volume)
            ->filter(fn (Volume $volume): bool => $volume->removed_at === null && $volume->service_instance_id !== $this->id);

        return new Collection([...$this->volumes->all(), ...$shared->values()->all()]);
    }

    /**
     * Keeps data on one server: a database, or any service that mounts a
     * volume (own or shared) that isn't for several servers (D170). One replica, never moved automatically
     * (docs/02 §6, docs/14 §2).
     */
    public function isStateful(): bool
    {
        $this->loadMissing('service');

        return $this->service->kind->isStateful() || $this->mountedVolumes()->contains(static fn (Volume $volume): bool => ! $volume->onSeveralServers());
    }

    /**
     * Its old version stops before the new one starts (docs/04 §8): two
     * copies never run on the same data. Databases always; any other
     * service that mounts a volume (own or shared, as $spec, the
     * deployment's revision, recorded it or as it mounts now) unless its
     * deploy settings say the app handles two copies on its data.
     */
    public function stopsBeforeStart(ServiceSpec $spec): bool
    {
        if ($spec->kind->isStateful()) {
            return true;
        }

        return ! $spec->deploy->overlapOnVolumes && ($spec->volumes !== [] || $this->mountedVolumes()->isNotEmpty());
    }

    /**
     * @return HasMany<Placement, $this>
     */
    public function placements(): HasMany
    {
        return $this->hasMany(Placement::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'build' => BuildSettings::class,
            'deploy' => DeploySettings::class,
            'scaling' => ScalingSettings::class,
            'preview_strategy' => PreviewStrategy::class,
            'preview_sanitize_command' => 'array',
            'removed_at' => 'datetime',
            'plan' => ServicePlanData::class,
            'placement_issue' => PlacementIssueData::class,
            'waf_mode' => WafMode::class,
            'waf_paranoia' => 'integer',
            'waf_inspect_body_kib' => 'integer',
            'waf_mode_changed_at' => 'datetime',
            'security_updates' => 'boolean',
            'stopped_at' => 'datetime',
            'last_auto_rollback_at' => 'datetime',
            'auto_update' => AutoUpdateMode::class,
            'auto_update_window' => UpdateWindowData::class,
            'hibernation_mode' => HibernationMode::class,
            'hibernation_idle_minutes' => 'integer',
            'hibernation_scheduler_ack_at' => 'datetime',
            'hibernation_scheduler_ack' => 'array',
            'hibernation_recommendation_dismissed_at' => 'datetime',
            'replica_hint' => ReplicaHintFinding::class,
            'replica_hint_dismissed_at' => 'datetime',
            'storage_provider' => StorageProvider::class,
            'external_check' => ExternalCheckData::class,
        ];
    }
}
