<?php

declare(strict_types=1);

namespace App\Models\Moves;

use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\User;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person said that a server is off and moved the data it used on shared
 * storage to another one (D170, contract-2 §3.8). While it is open, the new
 * server may pass over the old one's claim, and the old one is told to stop a
 * database that still runs there. Nothing but that confirmation creates one.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int $volume_id
 * @property int $service_instance_id
 * @property int $storage_id
 * @property int $from_server_id
 * @property int|null $server_move_id
 * @property int|null $confirmed_by
 * @property Carbon $confirmed_at
 * @property Carbon|null $ended_at the old server let go of the data, or it was removed
 * @property Carbon|null $stopped_at its database still ran there and was stopped
 * @property Carbon|null $closed_at someone has seen that
 * @property int|null $closed_by
 * @property list<string> $workloads the old server's workloads that used it
 * @property Carbon|null $running_since the old server reports one of them running
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Volume $volume
 * @property-read ServiceInstance $serviceInstance
 * @property-read Storage $storage
 * @property-read Server $from
 * @property-read ServerMove|null $move
 * @property-read User|null $confirmer
 */
#[Fillable(['team_id', 'volume_id', 'service_instance_id', 'storage_id', 'from_server_id', 'server_move_id', 'confirmed_by', 'confirmed_at', 'workloads'])]
final class VolumeTakeover extends Model
{
    use BelongsToTeam, HasPublicId;

    public static function publicIdPrefix(): string
    {
        return 'vto';
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /**
     * @return BelongsTo<Volume, $this>
     */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class);
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'from_server_id');
    }

    /**
     * @return BelongsTo<ServerMove, $this>
     */
    public function move(): BelongsTo
    {
        return $this->belongsTo(ServerMove::class, 'server_move_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'ended_at' => 'datetime', 'stopped_at' => 'datetime', 'closed_at' => 'datetime', 'running_since' => 'datetime', 'workloads' => 'array'];
    }
}
