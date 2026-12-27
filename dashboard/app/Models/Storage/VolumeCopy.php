<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Storage\VolumeCopyReason;
use App\Enums\Storage\VolumeCopyStatus;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\Server;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An old copy of a volume's data (D170): what a move, going back or a
 * restore to another storage left behind. It carries the same volume id as
 * the current data, so only `docker_name` says which one is meant. Never
 * deleted by launchroom itself: a person asks for it, or the deletion of
 * its service does.
 *
 * @property int $id
 * @property string $public_id
 * @property int $server_id
 * @property int|null $storage_id null: the server's built-in disk
 * @property int|null $volume_id
 * @property string $volume_public_id
 * @property string $service_public_id
 * @property string $environment_public_id
 * @property string $docker_name
 * @property string $label display only: "<service> in <project> / <environment>"
 * @property int|null $size_bytes
 * @property VolumeCopyReason $reason
 * @property int|null $storage_move_id
 * @property VolumeCopyStatus $status
 * @property Carbon|null $requested_at
 * @property int|null $requested_by
 * @property Carbon|null $deleted_at
 * @property string|null $message why the server didn't delete it yet
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 * @property-read Storage|null $storage
 * @property-read Volume|null $volume
 */
#[Fillable(['team_id', 'server_id', 'storage_id', 'volume_id', 'volume_public_id', 'service_public_id', 'environment_public_id', 'docker_name', 'label', 'size_bytes', 'reason', 'storage_move_id'])]
final class VolumeCopy extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @use HasStatusTransitions<VolumeCopyStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'kept',
    ];

    public static function publicIdPrefix(): string
    {
        return 'vcp';
    }

    /**
     * Copies that still take space.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', '!=', VolumeCopyStatus::Deleted->value);
    }

    /**
     * What the interface lists: not the leftovers of an unfinished move.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function listed(Builder $query): void
    {
        $query->where('status', '!=', VolumeCopyStatus::Deleted->value)->where('reason', '!=', VolumeCopyReason::Unfinished->value);
    }

    /**
     * @param  VolumeCopyStatus  $from
     * @param  VolumeCopyStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->forceFill(match ($to) {
            VolumeCopyStatus::Requested => ['requested_at' => now(), 'message' => null],
            VolumeCopyStatus::Deleted => ['deleted_at' => now(), 'message' => $note],
            default => ['requested_at' => null, 'requested_by' => null, 'message' => null],
        });
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /**
     * @return BelongsTo<Volume, $this>
     */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'reason' => VolumeCopyReason::class,
            'status' => VolumeCopyStatus::class,
            'requested_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
