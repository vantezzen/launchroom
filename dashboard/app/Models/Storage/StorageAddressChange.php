<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Data\Storage\NetworkAddress;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Storage\NfsVersion;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\Server;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Another address, port, folder or version of a network storage, set by hand
 * (D170, docs/14 §19.8). The storage keeps the old values until it is done.
 *
 * @property int $id
 * @property int $storage_id
 * @property int $server_id the server that looks for the storage there first
 * @property StorageAddressChangeStatus $status
 * @property string $host
 * @property int $port
 * @property string $export_path
 * @property NfsVersion $nfs_version
 * @property int|null $daemon_task_id
 * @property Carbon|null $stopping_since
 * @property Carbon|null $finished_at
 * @property string|null $failure a StorageSetupRefusal, or `failed`
 * @property string|null $message
 * @property string|null $found_address the address a refusal is about
 * @property int|null $started_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Storage $storage
 * @property-read Server $server
 * @property-read DaemonTask|null $task
 */
#[Fillable(['team_id', 'storage_id', 'server_id', 'host', 'port', 'export_path', 'nfs_version', 'daemon_task_id', 'started_by'])]
final class StorageAddressChange extends Model
{
    use BelongsToTeam;

    /** @use HasStatusTransitions<StorageAddressChangeStatus> */
    use HasStatusTransitions;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'checking',
    ];

    /**
     * Those that wait until nothing on $serverId uses the storage.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function stopping(Builder $query, int $serverId): void
    {
        $query->where('status', StorageAddressChangeStatus::Stopping->value)
            ->whereHas('storage.servers', static fn (Builder $seen) => $seen->where('server_id', $serverId));
    }

    public function address(): NetworkAddress
    {
        return new NetworkAddress($this->host, $this->export_path, $this->port, $this->nfs_version);
    }

    /**
     * @param  StorageAddressChangeStatus  $from
     * @param  StorageAddressChangeStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->forceFill([
            'message' => $note,
            ...($to === StorageAddressChangeStatus::Stopping ? ['stopping_since' => now()] : ['finished_at' => now()]),
        ]);
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        StorageUpdated::about($this->storage()->firstOrFail());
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
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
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
            'status' => StorageAddressChangeStatus::class,
            'port' => 'integer',
            'nfs_version' => NfsVersion::class,
            'stopping_since' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
