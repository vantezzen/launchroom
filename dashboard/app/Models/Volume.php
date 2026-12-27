<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Backups\VolumeConsistency;
use App\Enums\ServerStatus;
use App\Enums\Storage\VolumeAccess;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasPublicId;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Support\Protocol\Grammar;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * A named volume of a service instance, pinned to a server once placed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_instance_id
 * @property string $mount_path
 * @property int|null $server_id null while it isn't on a server yet, and with VolumeAccess::SeveralServers
 * @property VolumeAccess $access
 * @property int|null $storage_id where its data is (D170); null: the server's built-in disk
 * @property int $claim_epoch grows with every move to another server, so a storage both reach knows who came last (D170)
 * @property string|null $docker_name set once it moved or was restored to another storage; null: derived from the id
 * @property int|null $size_bytes
 * @property VolumeConsistency $backup_consistency how backups read it (docs/14 §2)
 * @property bool $backup_enabled false: "Back up this volume" is off; no new backups of it (existing ones expire)
 * @property int|null $backup_disabled_by who turned it off
 * @property Carbon|null $backup_disabled_at
 * @property Carbon|null $removed_at staged removal: leaves the service with the next deploy, then retired (docs/14 §9.12)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Storage|null $storage
 * @property-read ServiceInstance $serviceInstance
 * @property-read Collection<int, VolumeMount> $mounts
 * @property-read User|null $backupDisabledBy
 */
#[Fillable(['team_id', 'service_instance_id', 'mount_path', 'server_id', 'storage_id', 'backup_consistency'])]
final class Volume extends Model
{
    use BelongsToTeam, HasPublicId;

    /** @var array<string, mixed> */
    protected $attributes = [
        'access' => 'one_server',
        'claim_epoch' => 1,
        'backup_consistency' => 'live',
        'backup_enabled' => true,
    ];

    protected static function booted(): void
    {
        self::updating(static function (self $volume): void {
            if ($volume->isDirty('access') || ($volume->isDirty('server_id') && $volume->getOriginal('server_id') !== null)) {
                $volume->claim_epoch++;
            }
        });
    }

    public static function publicIdPrefix(): string
    {
        return 'vol';
    }

    /**
     * Host-side volume name (docs/09 R3): generated from the id, and a fresh
     * one each time its data moves to another storage, because Docker can't
     * change where an existing volume is (D170).
     */
    public function dockerName(): string
    {
        return $this->docker_name ?? $this->derivedDockerName();
    }

    /** The name data of this volume gets on any server's built-in disk, also a Bucket's copy on another server (D160). */
    public function derivedDockerName(): string
    {
        return self::dockerNameOf($this->public_id);
    }

    public static function dockerNameOf(string $publicId): string
    {
        return Grammar::VOLUME_PREFIX.substr(hash('sha256', $publicId), 0, 16);
    }

    /** A name for this volume's data at a new location (D170). */
    public static function freshDockerName(): string
    {
        return Grammar::VOLUME_PREFIX.bin2hex(random_bytes(8));
    }

    /**
     * Volumes $serverId may run a workload on: its own, and those several
     * servers use on a storage that is connected to it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onServer(Builder $query, int $serverId): void
    {
        $query->where(static fn (Builder $on) => $on->where('server_id', $serverId)
            ->orWhere(static fn (Builder $several) => $several->where('access', VolumeAccess::SeveralServers->value)
                ->whereIn('storage_id', StorageServer::query()->select('storage_id')->where('server_id', $serverId)->where('connected', true))));
    }

    public function onSeveralServers(): bool
    {
        return $this->access === VolumeAccess::SeveralServers;
    }

    /** Its data exists somewhere: a deploy has put it on a server. */
    public function isPlaced(): bool
    {
        return $this->server_id !== null || $this->onSeveralServers();
    }

    /** Whether a workload on that server may mount it. */
    public function isOn(int $serverId): bool
    {
        if (! $this->onSeveralServers()) {
            return $this->server_id === $serverId;
        }

        $this->loadMissing('storage.servers');

        return $this->storage?->seenBy($serverId)?->connected === true;
    }

    /** The server that has it, or all that use it, as people read it; null before its first deploy. */
    public function serverNames(): ?string
    {
        if (! $this->onSeveralServers()) {
            return $this->loadMissing('server')->server?->name;
        }

        $this->loadMissing('storage.servers.server');
        $names = $this->storage?->servers->filter(static fn (StorageServer $row): bool => $row->connected)->map(static fn (StorageServer $row): string => $row->server->name)->sort()->values()->all() ?? [];

        return $names === [] ? null : Arr::join($names, ', ', ' and ');
    }

    /**
     * The one server that backs it up, restores it or deletes it. Of several,
     * one that has the storage, and best one that runs the service.
     */
    public function taskServer(): ?Server
    {
        if (! $this->onSeveralServers()) {
            return $this->loadMissing('server')->server;
        }

        $this->loadMissing('storage.servers.server');
        $running = Placement::query()->where('service_instance_id', $this->service_instance_id)->orderBy('slot')->orderBy('id')->pluck('server_id')->all();
        $rows = $this->storage?->servers->filter(static fn (StorageServer $row): bool => $row->connected && $row->server->status->isApproved())->all() ?? [];
        // Best first: it answers, it sees the storage, it runs the service.
        usort($rows, static fn (StorageServer $a, StorageServer $b): int => [$b->server->status === ServerStatus::Online, $b->isReady(), in_array($b->server_id, $running, true), $a->server_id]
            <=> [$a->server->status === ServerStatus::Online, $a->isReady(), in_array($a->server_id, $running, true), $b->server_id]);

        return $rows[0]->server ?? null;
    }

    /**
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /**
     * @return BelongsTo<ServiceInstance, $this>
     */
    public function serviceInstance(): BelongsTo
    {
        return $this->belongsTo(ServiceInstance::class);
    }

    /**
     * Other services of the environment that mount this volume too (D73).
     *
     * @return HasMany<VolumeMount, $this>
     */
    public function mounts(): HasMany
    {
        return $this->hasMany(VolumeMount::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function backupDisabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'backup_disabled_by');
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['access' => VolumeAccess::class, 'size_bytes' => 'integer', 'claim_epoch' => 'integer', 'backup_consistency' => VolumeConsistency::class, 'backup_enabled' => 'boolean', 'backup_disabled_at' => 'datetime', 'removed_at' => 'datetime'];
    }
}
