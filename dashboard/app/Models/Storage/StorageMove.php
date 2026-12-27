<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Broadcasting\ServiceActivityTopic;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Storage\StorageMoveStatus;
use App\Events\Broadcasts\ServiceActivityChanged;
use App\Events\Broadcasts\StorageMoveUpdated;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One service moving to another storage of its server (D170, docs/14 §19).
 * App\Actions\Storage\AdvanceStorageMoves does the steps; every step's time
 * is on the row, so a run continues where it was after a restart.
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_instance_id
 * @property int $server_id
 * @property int|null $to_storage_id null: the server's built-in disk
 * @property StorageMoveStatus $status
 * @property Carbon|null $cancel_requested_at
 * @property int|null $accepted_downtime_seconds what the dialog said, or the longer time someone agreed to
 * @property int|null $estimated_downtime_seconds from the last live passes
 * @property Carbon|null $downtime_confirmed_at someone agreed to a longer downtime; it isn't asked again
 * @property int|null $downtime_confirmed_by
 * @property Carbon|null $stopping_since the hold began
 * @property Carbon|null $stopped_at the last container stopped; only a pass created after it counts
 * @property Carbon|null $switched_at
 * @property Carbon|null $step_since
 * @property Carbon|null $finished_at
 * @property string|null $failure a VolumeCopyRefusal, `storage_missing`, `not_stopped`, `unhealthy` or `failed`
 * @property string|null $message
 * @property int|null $started_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ServiceInstance $serviceInstance
 * @property-read Server $server
 * @property-read Storage|null $toStorage
 * @property-read User|null $starter
 * @property-read Collection<int, StorageMoveVolume> $volumes
 */
#[Fillable(['team_id', 'service_instance_id', 'server_id', 'to_storage_id', 'started_by'])]
final class StorageMove extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @use HasStatusTransitions<StorageMoveStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'copying',
    ];

    public static function publicIdPrefix(): string
    {
        return 'stm';
    }

    public static function openFor(int $instanceId): ?self
    {
        return self::query()
            ->where('service_instance_id', $instanceId)
            ->whereIn('status', StorageMoveStatus::open())
            ->first();
    }

    /** Why something else can't work on the instance's data now, or null; $then: "Restore". */
    public static function blocks(int $instanceId, string $then): ?string
    {
        return self::openFor($instanceId) instanceof self ? "The data of this service is moving to another storage. {$then} once the move has finished." : null;
    }

    /**
     * @param  StorageMoveStatus  $from
     * @param  StorageMoveStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->forceFill(['step_since' => now()]);

        if ($note !== null) {
            $this->forceFill(['message' => $note]);
        }

        if ($to->isTerminal()) {
            $this->forceFill(['finished_at' => now()]);
        }

        if ($to === StorageMoveStatus::Succeeded) {
            $this->forceFill(['failure' => null, 'message' => null]);
        }
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        StorageMoveUpdated::about($this);
        ServiceActivityChanged::about($this->serviceInstance, ServiceActivityTopic::StorageMoves);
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
     * @return BelongsTo<Storage, $this>
     */
    public function toStorage(): BelongsTo
    {
        return $this->belongsTo(Storage::class, 'to_storage_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * @return HasMany<StorageMoveVolume, $this>
     */
    public function volumes(): HasMany
    {
        return $this->hasMany(StorageMoveVolume::class)->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StorageMoveStatus::class,
            'cancel_requested_at' => 'datetime',
            'stopping_since' => 'datetime',
            'stopped_at' => 'datetime',
            'switched_at' => 'datetime',
            'step_since' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
