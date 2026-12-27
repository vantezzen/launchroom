<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Enums\Storage\VolumeCopyPass;
use App\Models\DaemonTask;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One volume of a move between storages (D170): both names, the copy task
 * that runs for it and how far it got.
 *
 * @property int $id
 * @property int $storage_move_id
 * @property int $volume_id
 * @property int|null $from_storage_id null: the server's built-in disk
 * @property string $from_name
 * @property string $to_name
 * @property int|null $daemon_task_id the open pass; null between two
 * @property VolumeCopyPass $pass the kind of the last pass
 * @property int $passes completed live passes
 * @property int $retries failed passes of this step in a row
 * @property int $final_attempts
 * @property int|null $source_bytes
 * @property int|null $pass_copied_bytes of the last live pass that ended
 * @property int|null $pass_duration_ms
 * @property int|null $copied_bytes what the running pass copied so far
 * @property int|null $total_bytes what the running pass has to go through
 * @property Carbon|null $caught_up_at the live copy is close enough to stop the service
 * @property Carbon|null $verified_at a final pass compared both sides
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read StorageMove $move
 * @property-read Volume $volume
 * @property-read Storage|null $fromStorage
 * @property-read DaemonTask|null $task
 */
#[Fillable(['storage_move_id', 'volume_id', 'from_storage_id', 'from_name', 'to_name', 'source_bytes'])]
final class StorageMoveVolume extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = [
        'pass' => 'live',
        'passes' => 0,
        'retries' => 0,
        'final_attempts' => 0,
    ];

    /**
     * @return BelongsTo<StorageMove, $this>
     */
    public function move(): BelongsTo
    {
        return $this->belongsTo(StorageMove::class, 'storage_move_id');
    }

    /**
     * @return BelongsTo<Volume, $this>
     */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class);
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function fromStorage(): BelongsTo
    {
        return $this->belongsTo(Storage::class, 'from_storage_id');
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class, 'daemon_task_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pass' => VolumeCopyPass::class,
            'passes' => 'integer',
            'retries' => 'integer',
            'final_attempts' => 'integer',
            'source_bytes' => 'integer',
            'copied_bytes' => 'integer',
            'total_bytes' => 'integer',
            'caught_up_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }
}
