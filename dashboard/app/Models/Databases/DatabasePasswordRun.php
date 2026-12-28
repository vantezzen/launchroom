<?php

declare(strict_types=1);

namespace App\Models\Databases;

use App\Broadcasting\ServiceActivityTopic;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\DatabaseEngine;
use App\Enums\Databases\DatabasePasswordStatus;
use App\Events\Broadcasts\ServiceActivityChanged;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One password change of a managed database (D180, docs/14 §20). Moved
 * forward by AdvanceDatabasePasswords; `restoring` turns it around towards
 * the old password. `passwords` is encrypted under the project's key
 * (App\Services\Databases\PasswordVault): both while the run is open, then
 * only the one that no longer works.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $service_instance_id
 * @property DatabaseEngine $engine
 * @property DatabasePasswordStatus $status
 * @property bool $restoring
 * @property string|null $passwords
 * @property list<array{instance: int, deployment: int|null}> $services what restarts besides the database (service_instances.id) and its restart (deployments.id)
 * @property int|null $task_id
 * @property int $task_attempts tasks sent for the current step
 * @property int|null $database_deployment_id
 * @property bool $database_retried
 * @property Carbon|null $switched_at when the variable got the new password
 * @property Carbon|null $finished_at
 * @property string|null $error
 * @property int|null $actor_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ServiceInstance $serviceInstance
 * @property-read DaemonTask|null $task
 * @property-read Deployment|null $databaseDeployment
 * @property-read User|null $actor
 */
#[Fillable(['team_id', 'service_instance_id', 'engine', 'services', 'actor_id'])]
#[Hidden(['passwords'])]
final class DatabasePasswordRun extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @use HasStatusTransitions<DatabasePasswordStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'changing',
        'restoring' => false,
        'services' => '[]',
        'task_attempts' => 0,
        'database_retried' => false,
    ];

    public static function publicIdPrefix(): string
    {
        return 'dpw';
    }

    public static function openFor(int $instanceId): ?self
    {
        return self::query()->where('service_instance_id', $instanceId)->whereIn('status', DatabasePasswordStatus::open())->first();
    }

    /** Why something else can't work on the database now, or null; $then: "Restore". */
    public static function blocks(int $instanceId, string $then): ?string
    {
        return self::openFor($instanceId) instanceof self ? "The password of this database is being changed. {$then} once that has finished." : null;
    }

    /** The next step sends a task of its own. Doesn't save. */
    public function forgetTask(): void
    {
        $this->forceFill(['task_id' => null, 'task_attempts' => 0]);
        $this->setRelation('task', null);
    }

    /** Forgets which restarts were tried, so each may run again. Doesn't save. */
    public function restartSteps(): void
    {
        $this->forceFill([
            'services' => array_map(static fn (array $service): array => ['instance' => $service['instance'], 'deployment' => null], $this->services),
            'database_deployment_id' => null,
            'database_retried' => false,
        ]);
    }

    /**
     * @param  DatabasePasswordStatus  $from
     * @param  DatabasePasswordStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->forceFill(['error' => $note, ...($to->isTerminal() ? ['finished_at' => now()] : [])]);
        $this->forgetTask();
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        ServiceActivityChanged::about($this->serviceInstance, ServiceActivityTopic::Passwords);
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class, 'task_id');
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function databaseDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'database_deployment_id');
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
            'status' => DatabasePasswordStatus::class,
            'restoring' => 'boolean',
            'services' => 'array',
            'database_retried' => 'boolean',
            'switched_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
