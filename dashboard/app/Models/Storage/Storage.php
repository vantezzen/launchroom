<?php

declare(strict_types=1);

namespace App\Models\Storage;

use App\Data\Protocol\V1\StorageChecks;
use App\Data\Storage\StorageSpeedData;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Storage\NfsVersion;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSharing;
use App\Enums\Storage\StorageStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasDataColumns;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\HasStatusTransitions;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * An extra disk or network share service data lives on (D170). A server's
 * built-in disk (where Docker keeps volumes) has no row: a null `storage_id`
 * means that one everywhere.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name display only, unique per team
 * @property StorageKind $kind
 * @property StorageStatus $status
 * @property string $filesystem
 * @property string|null $uuid the filesystem's UUID, for kind disk
 * @property string|null $source a share's address, display only
 * @property string|null $host where network storage launchroom mounts is: an address or a name
 * @property int|null $port
 * @property string|null $export_path the folder it shares
 * @property NfsVersion|null $nfs_version
 * @property StorageChecks|null $checks what a server tried during the setup of network storage
 * @property Carbon|null $public_confirmed_at a person said it may have a public address
 * @property int|null $public_confirmed_by
 * @property StorageSharing $sharing as its server reported it
 * @property Carbon|null $shared_confirmed_at a person said several servers may use it (sharing unknown)
 * @property int|null $shared_confirmed_by
 * @property int|null $owner_server_id the one server that may use it; null when it is shared
 * @property string|null $model
 * @property string|null $serial
 * @property Carbon|null $temporary_ack_at a person said it isn't a temporary disk
 * @property int|null $setup_task_id
 * @property int|null $test_task_id
 * @property StorageSpeedData|null $speed
 * @property Carbon|null $speed_tested_at
 * @property Carbon|null $first_test_due_at when the test after its setup may start; null once it is over
 * @property int $first_test_tries
 * @property string|null $failure a StorageSetupRefusal, or `failed`
 * @property string|null $failure_message
 * @property Carbon|null $removed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server|null $owner
 * @property-read DaemonTask|null $setupTask
 * @property-read DaemonTask|null $testTask
 * @property-read Collection<int, StorageServer> $servers
 * @property-read Collection<int, Volume> $volumes
 * @property-read Collection<int, VolumeCopy> $copies
 * @property-read StorageAddressChange|null $addressChange the latest one
 */
#[Fillable(['team_id', 'name', 'kind', 'filesystem', 'uuid', 'source', 'host', 'port', 'export_path', 'nfs_version', 'sharing', 'owner_server_id', 'model', 'serial', 'temporary_ack_at'])]
final class Storage extends Model
{
    use BelongsToTeam, HasDataColumns, HasPublicId;

    /** @use HasStatusTransitions<StorageStatus> */
    use HasStatusTransitions;

    public const int NAME_LENGTH = 64;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'setting_up',
    ];

    public static function publicIdPrefix(): string
    {
        return 'sto';
    }

    /**
     * Not removed ones: what the interface lists.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->whereNull('removed_at');
    }

    /**
     * What $server is told about (NodeState `storages`): set up and its own,
     * or shared and used there.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function declaredOn(Builder $query, Server $server): void
    {
        $query->where('team_id', $server->team_id)
            ->where('status', StorageStatus::Ready->value)
            ->whereHas('servers', static fn (Builder $seen) => $seen->where('server_id', $server->id)->where('connected', true));
    }

    /**
     * New ones whose first speed test is still to come.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function firstTestDue(Builder $query): void
    {
        $query->where('status', StorageStatus::Ready->value)->where('first_test_due_at', '<=', now());
    }

    /** Several servers may use it at the same time (its filesystem is made for it, or a person said so). */
    public function isShared(): bool
    {
        return $this->sharing === StorageSharing::Shared
            || ($this->sharing === StorageSharing::Unknown && $this->shared_confirmed_at !== null);
    }

    /** A network share, for its picture and the warning about databases. */
    public function isNetwork(): bool
    {
        return $this->kind === StorageKind::Nfs || ($this->kind === StorageKind::Mount && ($this->source !== null || $this->sharing !== StorageSharing::OneServer));
    }

    /** What a server that uses it sees. One that is still being connected doesn't use it yet. */
    public function seenBy(int $serverId): ?StorageServer
    {
        return $this->servers->first(static fn (StorageServer $server): bool => $server->server_id === $serverId && $server->connected);
    }

    /**
     * @param  StorageStatus  $from
     * @param  StorageStatus  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->forceFill(match ($to) {
            StorageStatus::Failed => ['failure_message' => $note],
            StorageStatus::Removed => ['removed_at' => now()],
            default => ['failure' => null, 'failure_message' => null],
        });
    }

    protected function transitioned(HasTransitionTable $from, HasTransitionTable $to): void
    {
        StorageUpdated::about($this);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'owner_server_id');
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function setupTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class, 'setup_task_id');
    }

    /**
     * @return BelongsTo<DaemonTask, $this>
     */
    public function testTask(): BelongsTo
    {
        return $this->belongsTo(DaemonTask::class, 'test_task_id');
    }

    /**
     * @return HasMany<StorageServer, $this>
     */
    public function servers(): HasMany
    {
        return $this->hasMany(StorageServer::class);
    }

    /**
     * @return HasOne<StorageAddressChange, $this>
     */
    public function addressChange(): HasOne
    {
        return $this->hasOne(StorageAddressChange::class)->latestOfMany();
    }

    /**
     * @return HasMany<Volume, $this>
     */
    public function volumes(): HasMany
    {
        return $this->hasMany(Volume::class);
    }

    /**
     * @return HasMany<VolumeCopy, $this>
     */
    public function copies(): HasMany
    {
        return $this->hasMany(VolumeCopy::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => StorageKind::class,
            'status' => StorageStatus::class,
            'sharing' => StorageSharing::class,
            'port' => 'integer',
            'nfs_version' => NfsVersion::class,
            'checks' => StorageChecks::class,
            'public_confirmed_at' => 'datetime',
            'shared_confirmed_at' => 'datetime',
            'temporary_ack_at' => 'datetime',
            'speed' => StorageSpeedData::class,
            'speed_tested_at' => 'datetime',
            'first_test_due_at' => 'datetime',
            'first_test_tries' => 'integer',
            'removed_at' => 'datetime',
        ];
    }
}
