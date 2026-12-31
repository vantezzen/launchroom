<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Data\Imports\ImportItemState;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Project;
use App\Models\Service;
use App\Models\Transfers\DataImportRun;
use Carbon\CarbonImmutable;
use Database\Factories\ImportRunItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One row of an import run (docs/25 §5.2): a project, a logical database,
 * a volume or a domain, with its step ({@see ImportItemStep}, only through
 * {@see advanceTo()}) and its status ({@see ImportItemStatus}, only through
 * transitionTo()). Each step records the ids it created, so a retry or a
 * restart continues instead of creating twice.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $import_run_id
 * @property ImportItemKind $kind
 * @property string $key
 * @property string $project_key
 * @property int $position
 * @property list<string> $depends_on plan keys of the items it waits for
 * @property ImportItemStep $step
 * @property ImportItemStatus $status
 * @property string|null $failed_step the step that failed (ImportItemStep value)
 * @property string|null $message
 * @property int|null $expected_bytes
 * @property int|null $copied_bytes
 * @property int|null $project_id
 * @property int|null $service_id
 * @property int|null $data_import_run_id
 * @property int|null $deployment_id
 * @property int|null $domain_id
 * @property int|null $daemon_task_id the task the current step waits for
 * @property ImportItemState $state ids and counts the steps recorded
 * @property CarbonImmutable|null $resume_at waits (a copy slot, a rate limit) until then
 * @property int $attempts
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ImportRun $run
 * @property-read Project|null $project
 * @property-read Service|null $service
 * @property-read DataImportRun|null $dataImportRun
 * @property-read Deployment|null $deployment
 * @property-read Domain|null $domain
 * @property-read DaemonTask|null $daemonTask
 */
#[Fillable(['team_id', 'import_run_id', 'kind', 'key', 'project_key', 'position', 'depends_on', 'step', 'expected_bytes'])]
#[UseFactory(ImportRunItemFactory::class)]
final class ImportRunItem extends Model
{
    use BelongsToTeam, HasDataColumns;

    /** @use HasFactory<ImportRunItemFactory> */
    use HasFactory;

    use HasPublicId;

    /** @use HasStatusTransitions<ImportItemStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
        'depends_on' => '[]',
        'state' => '{}',
        'attempts' => 0,
    ];

    public static function publicIdPrefix(): string
    {
        return 'iri';
    }

    /**
     * Moves to the next step of its kind (the step table) and saves.
     */
    public function advanceTo(ImportItemStep $step): void
    {
        if ($step->kind() !== $this->kind) {
            throw new LogicException("{$step->value} is not a step of a {$this->kind->value} item.");
        }

        $this->step->assertCanTransitionTo($step);
        $this->step = $step;
        $this->save();
    }

    /**
     * @param  ImportItemStatus  $from
     * @param  ImportItemStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->message = $note;

        if ($to === ImportItemStatus::Running && $this->started_at === null) {
            $this->started_at = now()->toImmutable();
        }

        if ($to === ImportItemStatus::Failed) {
            $this->failed_step = $this->step->value;
        }

        // Retry: from the failed step again, one attempt more.
        if ($from === ImportItemStatus::Failed && $to === ImportItemStatus::Pending) {
            $this->failed_step = null;
            $this->finished_at = null;
            $this->attempts++;
        }

        if ($to->isSettled() && $to !== ImportItemStatus::Failed) {
            $this->finished_at = now()->toImmutable();
        }
    }

    /**
     * @return BelongsTo<ImportRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ImportRun::class, 'import_run_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return BelongsTo<DataImportRun, $this>
     */
    public function dataImportRun(): BelongsTo
    {
        return $this->belongsTo(DataImportRun::class);
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function daemonTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ImportItemKind::class,
            'step' => ImportItemStep::class,
            'status' => ImportItemStatus::class,
            'position' => 'integer',
            'depends_on' => 'array',
            'expected_bytes' => 'integer',
            'copied_bytes' => 'integer',
            'attempts' => 'integer',
            'state' => ImportItemState::class,
            'resume_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
