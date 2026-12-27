<?php

declare(strict_types=1);

namespace App\Models\Security;

use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Security\SecurityPatchStatus;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\ServiceInstance;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One automatic security fix (D140, docs/22 §5.7): the build side updates
 * one package of a service instance from the version its live image runs
 * to a fixed one at build time, and records the outcome here. The security
 * center reads it ("Fixing automatically", "Fixed automatically"); the build side
 * writes it and re-evaluates the team's findings after every change. A
 * patch belongs to the findings with the same instance, ecosystem, name and
 * version (`from_version`); the latest row per key wins.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $project_id
 * @property int $environment_id
 * @property int $service_instance_id
 * @property int|null $deployment_id
 * @property string $ecosystem
 * @property string $name
 * @property string $from_version
 * @property string $to_version
 * @property string|null $lockfile repository-relative lockfile that still asks for from_version
 * @property SecurityPatchStatus $status
 * @property string|null $failure plain words, never build output
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $notified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Environment $environment
 * @property-read ServiceInstance $serviceInstance
 * @property-read Deployment|null $deployment
 */
#[Fillable(['team_id', 'project_id', 'environment_id', 'service_instance_id', 'deployment_id', 'ecosystem', 'name', 'from_version', 'to_version', 'lockfile', 'failure', 'started_at'])]
#[Table(name: 'security_patches')]
final class SecurityPatch extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @use HasStatusTransitions<SecurityPatchStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
    ];

    public static function publicIdPrefix(): string
    {
        return 'spt';
    }

    /**
     * @param  SecurityPatchStatus  $from
     * @param  SecurityPatchStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->forceFill(['finished_at' => now()]);

        if ($to === SecurityPatchStatus::Failed && $note !== null) {
            $this->forceFill(['failure' => mb_substr($note, 0, 500)]);
        }
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SecurityPatchStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }
}
