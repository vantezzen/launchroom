<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\Deployments\ContainerExitData;
use App\Data\Deployments\ProbeProgressData;
use App\Data\Deployments\PullProgressData;
use App\Data\Deployments\WorkloadIssueData;
use App\Enums\ProbeState;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One workload: a replica slot of a deployment on a server. Desired fields
 * come from the scheduler/orchestrator, observed ones from daemon reports
 * (docs/07 `placements`).
 *
 * @property int $id
 * @property int $service_instance_id
 * @property int $deployment_id
 * @property int $server_id
 * @property int $slot
 * @property string $workload_id
 * @property int $memory_mb
 * @property float $cpus CPU limit reserved (capacity accounting)
 * @property WorkloadRole $role
 * @property Carbon|null $drain_until
 * @property WorkloadPhase $phase
 * @property ProbeState|null $health
 * @property string|null $container_id
 * @property string|null $message
 * @property PullProgressData|null $pull in-flight image pull while `pulling` (docs/04 §11 "Pulls")
 * @property int $restart_count
 * @property Carbon|null $observed_at
 * @property Carbon|null $phase_changed_at when the observed phase last changed (D108)
 * @property ProbeProgressData|null $probe health check progress and launchroomd's port hint (D68)
 * @property WorkloadIssueData|null $issue clearly wrong (crash loop, port mismatch; D68)
 * @property ContainerExitData|null $last_exit the container's last exit (D68)
 * @property int|null $mesh_port mesh-published port on its server's mesh IP (App\Actions\Mesh\AllocateMeshPorts)
 * @property array<string, int>|null $mesh_extra_ports container port => mesh port of its service's private ports (D137)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Deployment $deployment
 * @property-read ServiceInstance $serviceInstance
 * @property-read Server $server
 */
#[Fillable(['team_id', 'service_instance_id', 'deployment_id', 'server_id', 'slot', 'workload_id', 'memory_mb', 'cpus', 'role', 'drain_until'])]
final class Placement extends Model
{
    use BelongsToTeam, HasDataColumns;

    /** @var array<string, mixed> */
    protected $attributes = [
        'role' => 'serving',
        'phase' => 'pending',
        'restart_count' => 0,
    ];

    /**
     * Not a leftover: launchroomd reported the container `removed`, so the
     * row only remembers a workload that is gone. It never counts as
     * running somewhere ("still runs on", docs/14 §13.2, §13.4).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function present(Builder $query): void
    {
        $query->where('phase', '!=', WorkloadPhase::Removed->value);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function leftover(Builder $query): void
    {
        $query->where('phase', WorkloadPhase::Removed->value);
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'slot' => 'integer',
            'memory_mb' => 'integer',
            'cpus' => 'float',
            'role' => WorkloadRole::class,
            'drain_until' => 'datetime',
            'phase' => WorkloadPhase::class,
            'health' => ProbeState::class,
            'restart_count' => 'integer',
            'observed_at' => 'datetime',
            'phase_changed_at' => 'datetime',
            'pull' => PullProgressData::class,
            'probe' => ProbeProgressData::class,
            'issue' => WorkloadIssueData::class,
            'last_exit' => ContainerExitData::class,
            'mesh_extra_ports' => 'array',
        ];
    }
}
