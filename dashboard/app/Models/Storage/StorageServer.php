<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Data\Protocol\V1\StorageClaim;
use App\Data\Protocol\V1\StorageFolder;
use App\Data\Protocol\V1\StorageMarker;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageProblem;
use App\Enums\Storage\StorageState;
use App\Models\Concerns\HasDataColumns;
use App\Models\DaemonTask;
use App\Models\Server;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\LaravelData\DataCollection;

/**
 * What one server sees of a storage it uses (D170), from its reports. The
 * sizes stay as last measured while the disk is missing.
 *
 * @property int $id
 * @property int $storage_id
 * @property int $server_id
 * @property StorageKind $kind how this server reaches it; the same share can be mounted by the server here and by launchroom there
 * @property string|null $mount_point where the server mounted it, for kind mount
 * @property StorageState|null $state null until the first report, and while the server has no Storage
 * @property Carbon|null $state_since
 * @property string|null $message
 * @property int|null $total_mb
 * @property int|null $free_mb
 * @property bool $in_use a container has it mounted
 * @property DataCollection<int, StorageFolder>|null $folders
 * @property Carbon|null $folders_measured_at
 * @property DataCollection<int, StorageClaim>|null $claims who uses which volume there, as last read
 * @property string|null $address the address in use here, of network storage launchroom mounts
 * @property Carbon|null $address_since
 * @property StorageProblem|null $problem
 * @property string|null $moved_to where the storage answers now, while this server still waits for `address`
 * @property bool $connected false until the server found the storage
 * @property int|null $connect_task_id
 * @property string|null $connect_failure a StorageSetupRefusal, or `failed`
 * @property string|null $connect_message
 * @property Carbon|null $reported_at
 * @property StorageMarker|null $marker what was found instead, for state mismatch and a refused setup
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Storage $storage
 * @property-read Server $server
 * @property-read DaemonTask|null $connectTask
 */
#[Fillable(['storage_id', 'server_id', 'kind', 'mount_point', 'connected'])]
final class StorageServer extends Model
{
    use HasDataColumns;

    /** @var array<string, mixed> */
    protected $attributes = [
        'in_use' => false,
        'connected' => true,
    ];

    public function isReady(): bool
    {
        return $this->state === StorageState::Ready;
    }

    public function folder(string $name): ?StorageFolder
    {
        return array_find($this->folders?->items() ?? [], static fn (StorageFolder $folder): bool => $folder->name === $name);
    }

    /**
     * Measured folder sizes in bytes, by Docker name.
     *
     * @return array<string, int>
     */
    public function folderBytes(): array
    {
        $sizes = [];

        foreach ($this->folders ?? [] as $folder) {
            if ($folder->sizeMb !== null) {
                $sizes[$folder->name] = $folder->sizeMb * 1024 * 1024;
            }
        }

        return $sizes;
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
    public function connectTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class, 'connect_task_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => StorageKind::class,
            'address_since' => 'datetime',
            'problem' => StorageProblem::class,
            'connected' => 'boolean',
            'state' => StorageState::class,
            'state_since' => 'datetime',
            'total_mb' => 'integer',
            'free_mb' => 'integer',
            'in_use' => 'boolean',
            'folders' => DataCollection::class.':'.StorageFolder::class,
            'folders_measured_at' => 'datetime',
            'claims' => DataCollection::class.':'.StorageClaim::class,
            'reported_at' => 'datetime',
            'marker' => StorageMarker::class,
        ];
    }
}
