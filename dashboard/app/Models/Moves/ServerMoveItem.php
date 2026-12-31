<?php

declare(strict_types=1);

namespace App\Models\Moves;

use App\Data\Moves\MovePlaceData;
use App\Data\Moves\MoveTransferData;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Moves\MoveItemKind;
use App\Enums\Moves\MoveItemStatus;
use App\Models\Backups\BackupRun;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataImportRun;
use App\Models\Transfers\DataTransfer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\LaravelData\DataCollection;

/**
 * One service of a server move (docs/14 §13.2) and where it is
 * ({@see MoveItemStatus}).
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $server_move_id
 * @property int $service_instance_id
 * @property MoveItemKind $kind
 * @property int $position
 * @property MoveItemStatus $status
 * @property string|null $failed_step the step that failed (MoveItemStatus value)
 * @property string|null $message the latest step's note or the failure
 * @property int|null $expected_bytes what the plan expected to copy (the latest backup's size)
 * @property int|null $copied_bytes what the exports copied
 * @property int|null $deployment_id the deployment that moves it (on the target, or back on the source)
 * @property int|null $prebuild_deployment_id the build for the target's platform
 * @property string|null $image what it will run on the target, loaded there before it stops
 * @property int|null $image_task_id the task that loads it
 * @property CarbonImmutable|null $image_loaded_at
 * @property int|null $backup_run_id the fresh backup before it stopped
 * @property DataCollection<int, MoveTransferData> $transfers per volume (null: the database): the fresh backup, the export and the import
 * @property DataCollection<int, MovePlaceData> $places where each volume goes, and where it was (D170)
 * @property int|null $target_version the target's desired-state version that declares the copied volumes
 * @property bool $stream its files go from one server to the other in one step (D170)
 * @property int $attempts
 * @property CarbonImmutable|null $stopped_at
 * @property CarbonImmutable|null $cutover_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ServerMove $move
 * @property-read ServiceInstance $serviceInstance
 * @property-read Deployment|null $deployment
 * @property-read Deployment|null $prebuildDeployment
 * @property-read DaemonTask|null $imageTask
 * @property-read BackupRun|null $backupRun
 */
#[Fillable(['team_id', 'server_move_id', 'service_instance_id', 'kind', 'position', 'expected_bytes', 'places'])]
final class ServerMoveItem extends Model
{
    use BelongsToTeam, HasDataColumns, HasPublicId;

    /** @use HasStatusTransitions<MoveItemStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
        'transfers' => '[]',
        'places' => '[]',
        'attempts' => 0,
        'stream' => false,
    ];

    public static function publicIdPrefix(): string
    {
        return 'smi';
    }

    /**
     * @param  MoveItemStatus  $from
     * @param  MoveItemStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->message = $note;

        if ($to === MoveItemStatus::Failed && $from !== MoveItemStatus::RollingBack) {
            $this->failed_step = $from->value;
        }

        if ($to === MoveItemStatus::Stopping) {
            $this->stopped_at = now();
        }

        if ($to === MoveItemStatus::Pending) {
            $this->forceFill([
                'failed_step' => null,
                'transfers' => [],
                'deployment_id' => null,
                'prebuild_deployment_id' => null,
                'image' => null,
                'image_task_id' => null,
                'image_loaded_at' => null,
                'backup_run_id' => null,
                'target_version' => null,
                'stream' => false,
                'copied_bytes' => null,
                'stopped_at' => null,
                // In place its data is on the target already.
                'cutover_at' => $this->kind === MoveItemKind::InPlace ? $this->cutover_at : null,
                'finished_at' => null,
            ]);
        }

        if (in_array($to, [MoveItemStatus::Done, MoveItemStatus::Failed, MoveItemStatus::RolledBack, MoveItemStatus::Cancelled, MoveItemStatus::Skipped], true)) {
            $this->finished_at = now();
        }
    }

    /**
     * The transfers of its volumes that go straight to the other server.
     *
     * @return list<DataTransfer>
     */
    public function streams(): array
    {
        $imports = array_values(array_filter(array_map(static fn (MoveTransferData $entry): ?string => $entry->import, $this->transfers->items()), is_string(...)));

        return ! $this->stream || $imports === [] ? [] : array_values(DataTransfer::query()
            ->whereIn('id', DataImportRun::query()->select('transfer_id')->where('team_id', $this->team_id)->whereIn('public_id', $imports))
            ->orderBy('id')
            ->get()
            ->all());
    }

    /** What the target has written of them so far, in bytes. */
    public function transferredBytes(): int
    {
        return array_sum(array_map(static fn (DataTransfer $transfer): int => $transfer->ackedBytes(), $this->streams()));
    }

    /** Whether the target has all of them. */
    public function arrived(): bool
    {
        $streams = $this->streams();

        return $streams !== [] && array_all($streams, static fn (DataTransfer $transfer): bool => $transfer->arrived());
    }

    /**
     * @return BelongsTo<ServerMove, $this>
     */
    public function move(): BelongsTo
    {
        return $this->belongsTo(ServerMove::class, 'server_move_id');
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
     * @return BelongsTo<Deployment, $this>
     */
    public function prebuildDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'prebuild_deployment_id');
    }

    /**
     * @return BelongsTo<BackupRun, $this>
     */
    public function backupRun(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class);
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function imageTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class);
    }

    /** Waiting for its image on the target; it still runs where it was. */
    public function loadingImage(): bool
    {
        return $this->image_task_id !== null && $this->image_loaded_at === null
            && in_array($this->status, [MoveItemStatus::Pending, MoveItemStatus::Building, MoveItemStatus::BackingUp], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MoveItemKind::class,
            'status' => MoveItemStatus::class,
            'position' => 'integer',
            'expected_bytes' => 'integer',
            'copied_bytes' => 'integer',
            'stream' => 'boolean',
            'transfers' => DataCollection::class.':'.MoveTransferData::class.',default',
            'places' => DataCollection::class.':'.MovePlaceData::class.',default',
            'target_version' => 'integer',
            'attempts' => 'integer',
            'image_loaded_at' => 'datetime',
            'stopped_at' => 'datetime',
            'cutover_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
