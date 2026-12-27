<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\FoundStorage;
use App\Data\Protocol\V1\StorageMarker;
use App\Data\Protocol\V1\Tasks\StorageDevice;
use App\Data\Protocol\V1\Tasks\StorageMarkerRef;
use App\Data\Protocol\V1\Tasks\StorageSetupSpec;
use App\Data\Storage\AddStorageInput;
use App\Enums\AuditAction;
use App\Enums\ServerStatus;
use App\Enums\Storage\FoundDiskAction;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSetupAction;
use App\Enums\Storage\StorageSharing;
use App\Events\Broadcasts\StorageUpdated;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\User;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\FoundDisk;
use App\Services\Storage\FoundDisks;
use App\Services\Storage\StorageNames;
use App\Services\Tasks\DaemonTasks;
use App\Support\Storage\StorageWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uses a disk or network share of a server for service data (D170): with
 * the filesystem it has, with the data of an earlier storage, or formatted
 * first. Everything about the disk is read from the server's last report;
 * the server checks it again before it writes.
 */
final readonly class AddStorage
{
    /** Formatting a large disk takes a few minutes; waiting for the server counts too. */
    public const int TIMEOUT_SECONDS = 1800;

    /** The filesystem launchroom formats disks with. */
    private const string FORMAT = 'ext4';

    public function __construct(
        private FoundDisks $disks,
        private StorageNames $names,
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Server $server, AddStorageInput $input, User $user, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($server, $input, $user, $actor): Storage {
            $server = Server::query()->whereKey($server->id)->lock(Server::ROW_LOCK)->firstOrFail();

            if (! DeclaredStorages::supported($server)) {
                throw DomainRuleViolation::conflict(StorageWords::unavailableHint($server->name, $server->storage_unavailable).'.');
            }

            if ($server->status !== ServerStatus::Online) {
                throw DomainRuleViolation::conflict("{$server->name} is offline. Try again once it is back.");
            }

            $disk = $this->disks->find($server, $input->found)
                ?? throw DomainRuleViolation::on('found', "{$server->name} doesn’t see this disk any more. Look at its disks again.");

            if (! $disk->action instanceof FoundDiskAction) {
                throw DomainRuleViolation::on('found', rtrim($disk->reason ?? 'This disk can’t be used', '.').'.');
            }

            if ($disk->action !== $input->action) {
                throw DomainRuleViolation::on('found', 'The disk changed since you opened this. Look at the server’s disks again.');
            }

            if (in_array($disk->action, [FoundDiskAction::TakeOver, FoundDiskAction::Redirect], true)) {
                throw DomainRuleViolation::on('found', 'This disk is taken over with its services. Reload the page.');
            }

            if ($disk->action === FoundDiskAction::Join) {
                return $this->join($server, $disk, $actor);
            }

            if ($disk->action === FoundDiskAction::Format && ! hash_equals((string) $disk->found->name, trim((string) $input->confirmName))) {
                throw DomainRuleViolation::on('confirmName', "Type {$disk->found->name} to format this disk.");
            }

            if ($disk->askTemporary && ! $input->temporaryAck) {
                throw DomainRuleViolation::on('temporaryAck', 'Confirm that your provider keeps this disk when the server stops.');
            }

            return $this->setUp($server, $disk, $input, $user, $actor);
        });
    }

    private function setUp(Server $server, FoundDisk $disk, AddStorageInput $input, User $user, AuditActor $actor): Storage
    {
        $found = $disk->found;
        $format = $disk->action === FoundDiskAction::Format;
        $uuid = $format ? Str::lower((string) Str::uuid()) : ($found->kind === StorageKind::Disk ? $found->uuid : null);

        if ($uuid !== null && Storage::query()->current()->where('uuid', $uuid)->when($disk->action === FoundDiskAction::Fork, static fn ($query) => $query->where('owner_server_id', $server->id))->exists()) {
            throw DomainRuleViolation::on('found', 'This disk is being set up already.');
        }

        $storage = Storage::query()->create([
            'team_id' => $server->team_id,
            'name' => $this->names->available($server->team_id, $input->name),
            'kind' => $found->kind,
            'filesystem' => $format ? self::FORMAT : (string) $found->filesystem,
            'uuid' => $uuid,
            'source' => $found->source,
            'sharing' => $format ? StorageSharing::OneServer : $found->sharing,
            'owner_server_id' => ! $format && $found->sharing === StorageSharing::Shared ? null : $server->id,
            'model' => $found->model,
            'serial' => $found->serial,
            'temporary_ack_at' => $disk->askTemporary ? now() : null,
        ]);
        $seen = StorageServer::query()->create(['storage_id' => $storage->id, 'server_id' => $server->id, 'kind' => $found->kind, 'mount_point' => $found->mountPoint]);

        $task = $this->tasks->create($server->team_id, new StorageSetupSpec(
            storage: DeclaredStorages::spec($storage, $seen),
            action: match ($disk->action) {
                FoundDiskAction::Format => StorageSetupAction::Format,
                FoundDiskAction::Adopt => StorageSetupAction::Adopt,
                FoundDiskAction::Fork => StorageSetupAction::Fork,
                default => StorageSetupAction::Create,
            },
            disk: $format ? new StorageDevice((string) $found->device, $found->sizeBytes, $found->serial) : null,
            expect: match (true) {
                $disk->action === FoundDiskAction::Fork && $disk->storage instanceof Storage => new StorageMarkerRef($disk->storage->public_id, DeclaredStorages::installation()),
                $disk->action === FoundDiskAction::Adopt && $found->marker instanceof StorageMarker => new StorageMarkerRef($found->marker->storage, $found->marker->installation),
                default => null,
            },
        ), self::TIMEOUT_SECONDS, pin: $server, requestedById: $user->id);
        $storage->forceFill(['setup_task_id' => $task->id])->save();

        $this->record($storage, $server, $found, match ($disk->action) {
            FoundDiskAction::Format => AuditAction::StorageFormatted,
            FoundDiskAction::Adopt => AuditAction::StorageAdopted,
            default => AuditAction::StorageCreated,
        }, $actor);
        StorageUpdated::about($storage);

        return $storage;
    }

    /** A second server uses a shared storage: nothing to set up, its state gets it. */
    private function join(Server $server, FoundDisk $disk, AuditActor $actor): Storage
    {
        $storage = $disk->storage ?? throw DomainRuleViolation::on('found', 'This storage doesn’t exist any more.');
        StorageServer::query()->firstOrCreate(['storage_id' => $storage->id, 'server_id' => $server->id], ['kind' => $disk->found->kind, 'mount_point' => $disk->found->mountPoint]);
        $this->record($storage, $server, $disk->found, AuditAction::StorageAttached, $actor);
        NodeStateInvalidated::servers([$server->id]);
        StorageUpdated::about($storage);

        return $storage;
    }

    private function record(Storage $storage, Server $server, FoundStorage $found, AuditAction $action, AuditActor $actor): void
    {
        $this->audit->handle(new AuditEntryData(
            action: $action,
            actor: $actor,
            teamId: $storage->team_id,
            subjectType: 'storage',
            subjectId: $storage->public_id,
            meta: array_filter([
                'name' => $storage->name,
                'server' => $server->public_id,
                'disk' => $found->name,
                'model' => $found->model,
                'serial' => $found->serial,
                'sizeBytes' => $found->sizeBytes,
                'source' => $found->source,
            ], static fn (mixed $value): bool => $value !== null),
        ));
    }
}
