<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\FoundStorage;
use App\Data\Protocol\V1\StorageMarker;
use App\Data\Protocol\V1\Tasks\StorageDevice;
use App\Data\Protocol\V1\Tasks\StorageSetupSpec;
use App\Data\Storage\FoundDiskRef;
use App\Enums\DaemonFeature;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\Storage\FoundDiskAction;
use App\Enums\Storage\StorageBlock;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageStatus;
use App\Models\InstanceSettings;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Services\Moves\HandoverPlanner;
use App\Support\Protocol\StorageMounts;
use App\Support\Servers\DeviceClassifier;
use App\Support\Storage\StorageWords;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * The disks and network shares a server reports besides its storages, each
 * with the one thing that can be done with it (D170, contract §3.5, §11.1).
 * The page shows them and AddStorage decides by the same rules.
 */
final readonly class FoundDisks
{
    /**
     * @return list<FoundDisk>
     */
    public function of(Server $server): array
    {
        $pending = $this->pending($server);

        return array_map(fn (FoundStorage $found): FoundDisk => $this->judge($server, $found, $pending), $server->found_storages->items ?? []);
    }

    public function find(Server $server, FoundDiskRef $ref): ?FoundDisk
    {
        foreach ($server->found_storages->items ?? [] as $found) {
            if ($ref->matches($found)) {
                return $this->judge($server, $found, $this->pending($server));
            }
        }

        return null;
    }

    /**
     * Storages the server's last report can't name yet: until a setup is
     * through and reported, their disk still looks like a new one.
     *
     * @return list<Storage>
     */
    private function pending(Server $server): array
    {
        return array_values(Storage::query()
            ->current()
            ->whereIn('status', [StorageStatus::SettingUp, StorageStatus::Ready])
            ->whereHas('servers', static fn (Builder $seen) => $seen->where('server_id', $server->id)->whereNull('reported_at'))
            ->with(['setupTask', 'servers'])
            ->get()
            ->all());
    }

    private static function isBeingSetUp(Storage $storage, Server $server, FoundStorage $found): bool
    {
        if ($storage->kind !== $found->kind) {
            return false;
        }

        if ($found->kind === StorageKind::Mount) {
            return $found->mountPoint !== null && $storage->seenBy($server->id)?->mount_point === $found->mountPoint;
        }

        if ($found->uuid !== null && $storage->uuid === $found->uuid) {
            return true;
        }

        $spec = $storage->setupTask?->taskSpec();

        return $spec instanceof StorageSetupSpec
            && $spec->disk instanceof StorageDevice
            && $spec->disk->device === $found->device
            && $spec->disk->sizeBytes === $found->sizeBytes
            && $spec->disk->serial === $found->serial;
    }

    /** @param  list<Storage>  $pending */
    private function judge(Server $server, FoundStorage $found, array $pending): FoundDisk
    {
        $storage = array_find($pending, static fn (Storage $storage): bool => self::isBeingSetUp($storage, $server, $found));

        if ($storage instanceof Storage) {
            return new FoundDisk($found, null, "Being set up as {$storage->name}", $storage);
        }

        if ($found->blocked instanceof StorageBlock) {
            return new FoundDisk($found, null, StorageWords::blocked($found->blocked));
        }

        if ($found->temporary === true) {
            return new FoundDisk($found, null, StorageWords::blocked(StorageBlock::Temporary));
        }

        if ($found->kind === StorageKind::Mount && ($found->mountPoint === null || ! StorageMounts::allowed($found->mountPoint))) {
            return new FoundDisk($found, null, StorageWords::blocked(StorageBlock::MountPath));
        }

        // A disk is found again by its filesystem's id: without one it can't be used, and it isn't blank either.
        if ($found->kind === StorageKind::Disk && $found->filesystem !== null && ($found->uuid === null || ! in_array($found->filesystem, StorageMounts::DISK_FILESYSTEMS, true))) {
            return new FoundDisk($found, null, StorageWords::blocked(StorageBlock::Filesystem));
        }

        if ($found->marker instanceof StorageMarker) {
            return $this->marked($server, $found, $found->marker);
        }

        // xfs and btrfs don't show their marker before they are mounted.
        $known = $this->byFilesystem($server, $found);

        if ($known instanceof Storage) {
            return $this->known($server, $found, $known);
        }

        $ask = $found->kind === StorageKind::Disk && $found->temporary === null && DeviceClassifier::classify($server->facts->hardware)->virtualized;

        // Nothing blocked and no filesystem: the server found the disk blank. Only then is formatting offered.
        if ($found->kind === StorageKind::Disk && $found->filesystem === null && $found->uuid === null) {
            return $found->device === null || $found->name === null
                ? new FoundDisk($found, null, StorageWords::blocked(StorageBlock::Unreadable))
                : new FoundDisk($found, FoundDiskAction::Format, askTemporary: $ask);
        }

        if ($found->filesystem === null) {
            return new FoundDisk($found, null, StorageWords::blocked(StorageBlock::Unreadable));
        }

        return new FoundDisk($found, FoundDiskAction::Create, askTemporary: $ask);
    }

    /** A disk between two servers, seen by $server. */
    private function moving(Server $server, FoundStorage $found, Storage $storage, ServerMove $move): FoundDisk
    {
        if ($move->status !== ServerMoveStatus::Running) {
            return new FoundDisk($found, null, $move->source_server_id === $server->id ? "{$storage->name} is coming back" : "This is {$storage->name}. Attach it to {$move->source->name} again", $storage, move: $move);
        }

        return match (true) {
            $move->source_server_id === $server->id => new FoundDisk($found, null, $move->released_at === null ? "{$storage->name} is moving to {$move->target->name}" : "{$storage->name} is safe to detach. Attach it to {$move->target->name}", $storage, move: $move),
            $move->target_server_id === $server->id => new FoundDisk($found, null, "{$storage->name} is arriving from {$move->source->name}", $storage, move: $move),
            $move->released_at !== null && $move->storage_task_id === null => new FoundDisk($found, FoundDiskAction::Redirect, storage: $storage, move: $move),
            default => new FoundDisk($found, null, "This is {$storage->name}, on its way from {$move->source->name} to {$move->target->name}", $storage, move: $move),
        };
    }

    /** A disk with launchroom's marker: a storage of this installation, or of another one. */
    private function marked(Server $server, FoundStorage $found, StorageMarker $marker): FoundDisk
    {
        if ($marker->installation !== InstanceSettings::instanceId()) {
            return new FoundDisk($found, null, 'Belongs to another launchroom installation');
        }

        // The id comes from the disk: only this team's records count.
        $storage = Storage::query()->current()->with('owner')->where('public_id', $marker->storage)->first();

        if (! $storage instanceof Storage) {
            return $found->filesystem === null
                ? new FoundDisk($found, null, StorageWords::blocked(StorageBlock::Unreadable))
                : new FoundDisk($found, FoundDiskAction::Adopt);
        }

        return $this->known($server, $found, $storage);
    }

    private function byFilesystem(Server $server, FoundStorage $found): ?Storage
    {
        if ($found->kind !== StorageKind::Disk || $found->uuid === null) {
            return null;
        }

        // Two when one was made from a copy of the other: this server's own first.
        return Storage::query()->current()->with('owner')->where('kind', StorageKind::Disk->value)->where('uuid', $found->uuid)
            ->orderByRaw('CASE WHEN owner_server_id = ? THEN 0 ELSE 1 END', [$server->id])->orderBy('id')->first();
    }

    private function known(Server $server, FoundStorage $found, Storage $storage): FoundDisk
    {
        if ($storage->team_id !== $server->team_id) {
            return new FoundDisk($found, null, 'Belongs to another team');
        }

        if ($storage->status === StorageStatus::SettingUp) {
            return new FoundDisk($found, null, 'Being set up', $storage);
        }

        if ($storage->isShared()) {
            return new FoundDisk($found, FoundDiskAction::Join, storage: $storage);
        }

        $move = ServerMove::query()->where('storage_id', $storage->id)->where('scope', ServerMoveScope::Storage->value)->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->with(['source', 'target'])->first();

        if ($move instanceof ServerMove) {
            return $this->moving($server, $found, $storage, $move);
        }

        if ($storage->owner_server_id === $server->id) {
            return new FoundDisk($found, null, $storage->status === StorageStatus::Detached ? "Disconnected as {$storage->name}. Connect it again on its page" : "Already in use as {$storage->name}", $storage);
        }

        $owner = $storage->owner;

        if ($storage->kind === StorageKind::Disk && $found->kind === StorageKind::Disk && $storage->status === StorageStatus::Ready && $owner instanceof Server && $server->supportsDaemonFeature(DaemonFeature::StorageClaims)) {
            if ($owner->status !== ServerStatus::Online || HandoverPlanner::gone($storage, $owner)) {
                return new FoundDisk($found, FoundDiskAction::TakeOver, storage: $storage, asksOff: $owner->status !== ServerStatus::Online);
            }

            // Only while its owner surely has the original (contract-2 §3.6).
            if ($storage->seenBy($owner->id)?->isReady() === true) {
                return new FoundDisk($found, FoundDiskAction::Fork, storage: $storage);
            }
        }

        return new FoundDisk($found, null, "This is {$storage->name} of {$storage->owner?->name}. Only one server can use it", $storage);
    }
}
