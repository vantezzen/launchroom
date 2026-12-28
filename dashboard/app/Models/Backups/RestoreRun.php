<?php

declare(strict_types=1);

namespace App\Models\Backups;

use App\Broadcasting\ServiceActivityTopic;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\FileDetailsMissing;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\Contracts\HasTransitionTable;
use App\Events\Broadcasts\ServiceActivityChanged;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One restore (docs/14 §5.1, docs/07 `restore_runs`).
 *
 * @property int $id
 * @property string $public_id
 * @property int $destination_id
 * @property string $snapshot_id
 * @property int $source_service_instance_id
 * @property int|null $target_service_instance_id
 * @property RestoreMode $mode
 * @property BackupSubject $subject database (dump) or volume (tar) snapshot
 * @property int|null $volume_id volume restores: the volume restored into
 * @property int|null $server_replacement_id restores started by "Replace server"
 * @property RestoreRunStatus $status
 * @property int|null $safety_backup_run_id
 * @property int|null $daemon_task_id
 * @property int|null $actor_id
 * @property int|null $size_bytes
 * @property int|null $expected_bytes what it writes, as planned (D170)
 * @property string|null $storage_choice in place: another storage than the data was on (`own` or its public id)
 * @property string|null $from_name where the data was before the switch
 * @property int|null $from_storage_id
 * @property Carbon|null $switched_at the new storage is current
 * @property int|null $switched_version the desired state that has it
 * @property Carbon|null $point_in_time base_backup restores: where replay stops (null: as far as the archive goes)
 * @property Carbon|null $restored_to base_backup restores: the last transaction replayed
 * @property FileDetailsMissing|null $details_missing why its files came without their extended attributes
 * @property int $attempts base_backup restores: how many ended early ({@see mayTryAgain()})
 * @property Carbon|null $retry_at when the next attempt starts
 * @property bool $archive_unusable it failed because the archive can't be used
 * @property string|null $error of the last attempt
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BackupDestination $destination
 * @property-read ServiceInstance $source
 * @property-read ServiceInstance|null $target
 * @property-read BackupRun|null $safetyBackup
 * @property-read DaemonTask|null $daemonTask
 * @property-read Volume|null $volume
 * @property-read User|null $actor
 */
#[Fillable(['team_id', 'destination_id', 'snapshot_id', 'source_service_instance_id', 'target_service_instance_id', 'mode', 'subject', 'volume_id', 'server_replacement_id', 'actor_id', 'point_in_time', 'expected_bytes', 'storage_choice'])]
final class RestoreRun extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @use HasStatusTransitions<RestoreRunStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'subject' => 'database',
        'attempts' => 0,
        'archive_unusable' => false,
    ];

    public static function publicIdPrefix(): string
    {
        return 'rsr';
    }

    /**
     * Whether a replay that failed may start over. It always starts from an
     * empty volume, and nothing used the database meanwhile, because it
     * stays held. On a replacement server the people wait for this data, so
     * launchroom keeps trying longer and they can pick the backup themselves.
     */
    public function mayTryAgain(): bool
    {
        return $this->subject === BackupSubject::BaseBackup && match ($this->server_replacement_id) {
            null => $this->attempts < config()->integer('launchroom.backups.point_in_time.replay_attempts'),
            default => $this->started_at?->gt(now()->subHours(config()->integer('launchroom.backups.point_in_time.replay_hours'))) !== false,
        };
    }

    /**
     * @param  RestoreRunStatus  $from
     * @param  RestoreRunStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        if ($to === RestoreRunStatus::Restoring) {
            $this->forceFill(['started_at' => $this->started_at ?? now()]);
        }

        if ($to->isTerminal()) {
            $this->forceFill(['finished_at' => now()]);
            $this->error = $note;
        }
    }

    /**
     * @return BelongsTo<BackupDestination, $this>
     */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'destination_id')->withTrashed();
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class, 'source_service_instance_id');
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class, 'target_service_instance_id');
    }

    /**
     * @return BelongsTo<BackupRun, $this>
     */
    public function safetyBackup(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class, 'safety_backup_run_id');
    }

    /**
     * @return BelongsTo<Volume, $this>
     */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class);
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function daemonTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class);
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
            'mode' => RestoreMode::class,
            'subject' => BackupSubject::class,
            'status' => RestoreRunStatus::class,
            'details_missing' => FileDetailsMissing::class,
            'attempts' => 'integer',
            'retry_at' => 'datetime',
            'archive_unusable' => 'boolean',
            'size_bytes' => 'integer',
            'point_in_time' => 'datetime',
            'restored_to' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        ServiceActivityChanged::about($this->source, ServiceActivityTopic::Backups);

        if ($this->target_service_instance_id !== null && $this->target_service_instance_id !== $this->source_service_instance_id) {
            ServiceActivityChanged::about($this->target, ServiceActivityTopic::Backups);
        }
    }
}
