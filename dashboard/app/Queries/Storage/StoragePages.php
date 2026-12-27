<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Protocol\V1\FoundStorage;
use App\Data\Protocol\V1\ServerTestDisk;
use App\Data\Servers\DeviceData;
use App\Data\Servers\DiskForecastData;
use App\Data\Servers\RetiredVolumeData;
use App\Data\Storage\FoundDiskData;
use App\Data\Storage\FoundDiskRef;
use App\Data\Storage\StorageAddressChangeData;
use App\Data\Storage\StorageAddressData;
use App\Data\Storage\StorageCanData;
use App\Data\Storage\StorageConnectableData;
use App\Data\Storage\StorageData;
use App\Data\Storage\StorageHostData;
use App\Data\Storage\StorageIndexPageData;
use App\Data\Storage\StorageServerData;
use App\Data\Storage\StorageServiceData;
use App\Data\Storage\StorageShowPageData;
use App\Data\Storage\StorageTestData;
use App\Data\Storage\StorageUnknownFolderData;
use App\Enums\DaemonTaskStatus;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Enums\Storage\FoundDiskAction;
use App\Enums\Storage\NfsVersion;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageProblem;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageSharing;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageStatus;
use App\Enums\Storage\StorageType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Models\Storage\StorageServer;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\User;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Queries\DiskForecasts;
use App\Services\Holds\Holds;
use App\Services\Holds\StorageAddressHolds;
use App\Services\Moves\HandoverServices;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\FoundDisk;
use App\Services\Storage\FoundDisks;
use App\Services\Storage\NetworkStorages;
use App\Services\Storage\OwnDisks;
use App\Services\Storage\StorageConflicts;
use App\Services\Storage\StorageUse;
use App\Support\Links;
use App\Support\Protocol\NfsAddress;
use App\Support\Storage\StorageSpeed;
use App\Support\Storage\StorageWords;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/** Props of the Storage pages (D170, docs/08 "Storage"). Callers authorize. */
final readonly class StoragePages
{
    private const int MIB = 1024 * 1024;

    /** After this a service that still runs waits for its network storage rather than for its own shutdown. */
    private const int STOP_MINUTES = 2;

    public function __construct(
        private StorageUsage $usage,
        private StorageMoves $moves,
        private StorageCopies $copies,
        private DiskForecasts $forecasts,
        private FoundDisks $disks,
        private StorageUse $use,
    ) {}

    public function index(Team $team, User $user): StorageIndexPageData
    {
        $services = $this->usage->of($team->id);
        $servers = Server::query()->where('team_id', $team->id)->approved()->orderBy('name')->get();
        $copies = VolumeCopy::query()->where('team_id', $team->id)->whereNull('storage_id')->listed()->with(['storage', 'server', 'volume.server', 'volume.storage.servers'])->orderByDesc('id')->get()->groupBy('server_id');

        $forecasts = $this->forecasts->for(array_values($servers->filter(OwnDisks::canFillUp(...))->map(static fn (Server $server): int => $server->id)->all()));
        $names = array_values(Storage::query()->current()->where('team_id', $team->id)->get()->map(static fn (Storage $storage): string => $storage->name)->all());

        return new StorageIndexPageData(
            teamId: $team->public_id,
            storages: $this->storages($team->id, $services),
            servers: array_values($servers->map(fn (Server $server): StorageHostData => $this->host(
                $server, $services["server:{$server->id}"] ?? [], $copies->get($server->id), $forecasts[$server->id] ?? null,
                DeclaredStorages::supported($server) ? array_map(fn (FoundDisk $disk): FoundDiskData => $this->found($disk, $names), $this->disks->of($server)) : [],
            ))->all()),
            moves: $this->moves->open($team->id, $user),
            can: $this->can($team->id, $user),
        );
    }

    public function show(Storage $storage, User $user): StorageShowPageData
    {
        $storage->load(['servers.server', 'servers.connectTask', 'owner', 'testTask', 'addressChange.server']);
        $services = $this->usage->of($storage->team_id);
        $copies = VolumeCopy::query()->where('storage_id', $storage->id)->listed()->with(['storage', 'server', 'volume.server', 'volume.storage.servers'])->orderByDesc('id')->get();

        return new StorageShowPageData(
            teamId: $storage->team->public_id,
            storage: $this->storages($storage->team_id, $services, $storage)[0],
            copies: $this->copies->data($copies),
            unknownFolders: $this->unknownFolders($storage),
            moves: $this->moves->open($storage->team_id, $user, $storage),
            can: $this->can($storage->team_id, $user),
            addedAt: $storage->created_at,
            measuredAt: $storage->servers->first()?->folders_measured_at,
            serial: $storage->serial,
            uuid: $storage->uuid,
            removeBlocked: $this->removeBlocked($storage),
            testFailed: $storage->testTask?->status === DaemonTaskStatus::Failed && $storage->first_test_due_at === null,
            addressChange: $this->addressChange($storage),
            connectable: $this->connectable($storage),
            handover: Handovers::of($storage),
            canMoveServer: Handovers::canMove($storage),
            takeovers: Takeovers::on($storage),
            retired: $this->retired($storage),
        );
    }

    /** A server's built-in disk, for its own page. */
    public function builtIn(Server $server, ?DiskForecastData $forecast): StorageHostData
    {
        $copies = VolumeCopy::query()->where('server_id', $server->id)->whereNull('storage_id')->listed()->with(['storage', 'server', 'volume.server', 'volume.storage.servers'])->orderByDesc('id')->get();

        return $this->host($server, $this->usage->of($server->team_id)["server:{$server->id}"] ?? [], $copies, $forecast);
    }

    /**
     * A server's storages, for its own page.
     *
     * @return list<StorageData>
     */
    public function onServer(Server $server): array
    {
        return array_values(array_filter(
            $this->storages($server->team_id, $this->usage->of($server->team_id)),
            static fn (StorageData $storage): bool => array_any($storage->servers, static fn (StorageServerData $seen): bool => $seen->id === $server->public_id),
        ));
    }

    /** How many storages need someone: gone, replaced by another disk, or on two servers. */
    public function attention(int $teamId): int
    {
        $storages = Storage::query()->current()->where('team_id', $teamId)->with('servers')->get();
        $conflicts = StorageConflicts::of($storages);

        return $storages->filter(static fn (Storage $storage): bool => isset($conflicts[$storage->id])
            || $storage->status === StorageStatus::Failed
            || ($storage->status === StorageStatus::Ready && $storage->servers->contains(static fn (StorageServer $seen): bool => ($seen->state !== null && ! $seen->isReady()) || $seen->problem?->blocksStarts() === true || $seen->connect_failure !== null)))->count();
    }

    /**
     * @param  array<string, list<StorageServiceData>>  $services
     * @return list<StorageData>
     */
    private function storages(int $teamId, array $services, ?Storage $only = null): array
    {
        $storages = $only instanceof Storage ? new Collection([$only]) : Storage::query()->current()->where('team_id', $teamId)->with(['servers.server', 'servers.connectTask', 'owner', 'testTask'])->orderBy('name')->get();
        $conflicts = StorageConflicts::of($storages);
        $forecasts = $this->forecasts->storages(array_map(static fn (Storage $storage): int => $storage->id, array_values($storages->all())));
        $copies = VolumeCopy::query()->whereIn('storage_id', $storages->modelKeys())->listed()->get()->groupBy('storage_id');

        return array_values($storages->map(static function (Storage $storage) use ($services, $conflicts, $forecasts, $copies): StorageData {
            $seen = $storage->servers->first(static fn (StorageServer $row): bool => $row->isReady()) ?? $storage->servers->first();
            $on = $services["storage:{$storage->id}"] ?? [];
            $old = $copies->get($storage->id);
            $oldBytes = $old === null ? 0 : array_sum($old->map(static fn (VolumeCopy $copy): int => $copy->size_bytes ?? 0)->all());

            return new StorageData(
                id: $storage->public_id,
                name: $storage->name,
                type: $storage->isNetwork() ? StorageType::Network : StorageType::Disk,
                status: $storage->status,
                filesystem: $storage->filesystem,
                model: $storage->model,
                source: $storage->source,
                servers: array_values($storage->servers->map(static fn (StorageServer $row): StorageServerData => self::server($storage, $row))->all()),
                totalBytes: $seen?->total_mb === null ? null : $seen->total_mb * self::MIB,
                freeBytes: $seen?->free_mb === null ? null : $seen->free_mb * self::MIB,
                usedByServicesBytes: array_sum(array_map(static fn (StorageServiceData $service): int => $service->bytes ?? 0, $on)),
                oldCopiesBytes: $oldBytes,
                oldCopies: $old?->count() ?? 0,
                services: $on,
                speed: $storage->speed === null ? null : self::speed($storage->speed->disk, $storage->speed_tested_at, $storage->servers->first(static fn (StorageServer $row): bool => $row->server->public_id === $storage->speed->serverId)?->server->name),
                testing: ($storage->testTask !== null && ! $storage->testTask->status->isTerminal()) || ($storage->first_test_due_at !== null && $seen?->isReady() === true),
                conflict: $conflicts[$storage->id] ?? [],
                canConfirmShared: $storage->sharing === StorageSharing::Unknown && ! $storage->isShared(),
                shared: $storage->isShared(),
                failure: $storage->status === StorageStatus::Failed ? $storage->failure_message : null,
                forecast: $forecasts[$storage->id] ?? null,
                href: route('storage.show', $storage, false),
                address: $storage->host === null ? null : new StorageAddressData($storage->host, $storage->port ?? NfsAddress::PORT, (string) $storage->export_path, $storage->nfs_version ?? NfsVersion::V42),
                failureReason: $storage->status === StorageStatus::Failed ? $storage->failure : null,
                buckets: $storage->checks?->xattr !== false && $storage->nfs_version !== NfsVersion::V41,
                locks: $storage->checks?->lock !== false,
            );
        })->all());
    }

    /**
     * @param  list<StorageServiceData>  $services
     * @param  Collection<int, VolumeCopy>|null  $copies
     * @param  list<FoundDiskData>  $found
     */
    private function host(Server $server, array $services, ?Collection $copies, ?DiskForecastData $forecast, array $found = []): StorageHostData
    {
        $test = OwnDisks::lastTest($server);
        $speed = $test?->result?->serverTest?->disk;

        return new StorageHostData(
            id: $server->public_id,
            name: $server->name,
            device: DeviceData::fromServer($server),
            href: Links::builtInDisk($server),
            serverHref: Links::server($server),
            status: $server->status,
            online: $server->status === ServerStatus::Online,
            unavailable: DeclaredStorages::supported($server) ? null : StorageWords::unavailableHint($server->name, $server->storage_unavailable),
            totalBytes: OwnDisks::totalBytes($server),
            freeBytes: OwnDisks::freeBytes($server),
            speed: $speed instanceof ServerTestDisk ? self::speed($speed, $test->finished_at, $server->name) : null,
            services: $services,
            copies: $copies instanceof Collection ? $this->copies->data($copies) : [],
            found: $found,
            measuredAt: $server->found_storages?->measuredAt,
            networkUnavailable: NetworkStorages::unavailable($server),
            firewallOff: NetworkStorages::firewallOff($server),
            forecast: $forecast,
        );
    }

    private static function server(Storage $storage, StorageServer $row): StorageServerData
    {
        $ready = $storage->status === StorageStatus::Ready;
        $state = $ready ? $row->state : null;
        $network = $storage->isNetwork();
        $problem = $state === null ? null : StorageWords::state($state, $storage->name, $row->server->name, $network);
        $hint = $state === null ? null : StorageWords::stateHint($state, $row->server->name, $network);

        if ($network && $state === StorageState::Missing && $row->address !== null && $row->moved_to !== null) {
            [$problem, $hint] = StorageWords::movedProblem($storage->name, $row->server->name, $row->address, $row->moved_to);
        }

        if ($ready && $problem === null && $row->problem instanceof StorageProblem) {
            [$problem, $hint] = StorageWords::addressProblem($row->problem, $storage->name, (string) $storage->host, $row->address, $row->server->name);
        }

        return new StorageServerData(
            $row->server->public_id,
            $row->server->name,
            Links::server($row->server),
            $state,
            $row->state_since,
            $row->mount_point,
            $row->in_use,
            $row->connected ? $problem : $row->connect_message,
            $row->connected ? $hint : null,
            address: $row->kind === StorageKind::Nfs ? $row->address : null,
            connecting: ! $row->connected && $row->connect_failure === null,
            connectFailure: $row->connected ? null : $row->connect_failure,
            asksPublic: $row->problem === StorageProblem::PublicAddress || ($row->connect_failure === StorageSetupRefusal::Public->value && ! $row->connected),
            mounts: $row->kind === StorageKind::Nfs,
            firewallOff: $row->kind === StorageKind::Nfs && NetworkStorages::firewallOff($row->server),
            publicIp: $row->address === null ? null : NetworkStorages::seenAs($row->server, $row->address),
        );
    }

    /** The change that runs, or the last one when it failed and nothing newer worked. */
    private function addressChange(Storage $storage): ?StorageAddressChangeData
    {
        $change = $storage->addressChange;

        if (! $change instanceof StorageAddressChange || in_array($change->status, [StorageAddressChangeStatus::Done, StorageAddressChangeStatus::Cancelled], true)) {
            return null;
        }

        $held = $change->status === StorageAddressChangeStatus::Stopping ? StorageAddressHolds::heldBy($storage->id) : [];

        return new StorageAddressChangeData(
            status: $change->status,
            to: new StorageAddressData($change->host, $change->port, $change->export_path, $change->nfs_version),
            server: $change->server->name,
            since: $change->stopping_since ?? $change->created_at,
            waitsFor: array_values(ServiceInstance::query()->whereIn('id', array_values(array_filter($held, static fn (int $id): bool => ! Holds::released([$id]))))->with('service')->orderBy('id')->get()->map(static fn (ServiceInstance $instance): string => $instance->service->name)->all()),
            slow: $change->stopping_since?->lt(now()->subMinutes(self::STOP_MINUTES)) === true,
            failure: $change->status === StorageAddressChangeStatus::Failed ? $change->message : null,
            asksPublic: $change->status === StorageAddressChangeStatus::Failed && $change->failure === StorageSetupRefusal::Public->value,
            foundAddress: $change->found_address,
            publicIp: $change->found_address === null ? null : NetworkStorages::seenAs($change->server, $change->found_address),
            firewallOff: NetworkStorages::firewallOff($change->server),
        );
    }

    /**
     * Servers of the team that don't use it yet, with why one can't.
     *
     * @return list<StorageConnectableData>
     */
    private function connectable(Storage $storage): array
    {
        if ($storage->host === null || $storage->status !== StorageStatus::Ready || ! $storage->isShared()) {
            return [];
        }

        $used = $storage->servers->map(static fn (StorageServer $row): int => $row->server_id)->all();

        return array_values(Server::query()->where('team_id', $storage->team_id)->approved()->whereNotIn('id', $used)->orderBy('name')->get()
            ->map(static fn (Server $server): StorageConnectableData => new StorageConnectableData(
                $server->public_id,
                $server->name,
                NetworkStorages::unavailable($server) ?? ($server->status === ServerStatus::Online ? null : "{$server->name} is offline"),
            ))->all());
    }

    /** @param  list<string>  $names */
    private function found(FoundDisk $disk, array $names): FoundDiskData
    {
        $found = $disk->found;
        $network = $found->kind === StorageKind::Mount && ($found->source !== null || $found->sharing !== StorageSharing::OneServer);
        $name = $found->kind === StorageKind::Mount ? $found->mountPoint ?? 'Mount' : $found->name ?? 'Disk';

        return new FoundDiskData(
            ref: FoundDiskRef::of($found),
            name: $name,
            type: $network ? StorageType::Network : StorageType::Disk,
            bytes: $found->sizeBytes,
            model: $found->model,
            serial: $found->serial,
            label: $found->label,
            source: $found->source,
            filesystem: $found->filesystem,
            mountPoint: $found->mountPoint,
            action: $disk->action,
            reason: $disk->reason,
            askTemporary: $disk->askTemporary,
            network: $network,
            suggestedName: $disk->action === FoundDiskAction::Fork
                ? $this->freeName(($disk->storage->name ?? 'data-disk').'-copy', $names)
                : $disk->storage->name ?? $this->freeName($this->nameOf($found, $network), $names),
            storage: $disk->storage?->public_id,
            storageName: $disk->storage?->name,
            from: $disk->move->source->name ?? $disk->storage?->owner?->name,
            services: in_array($disk->action, [FoundDiskAction::TakeOver, FoundDiskAction::Redirect], true) && $disk->storage?->owner_server_id !== null ? count(HandoverServices::onDisk($disk->storage, $disk->storage->owner_server_id)) : 0,
            asksOff: $disk->asksOff,
            move: $disk->move?->public_id,
        );
    }

    /** What the person called it already: its folder, else its label. */
    private function nameOf(FoundStorage $found, bool $network): string
    {
        if ($found->mountPoint !== null) {
            return basename($found->mountPoint);
        }

        if ($found->label !== null && preg_match('/^[a-z0-9][a-z0-9 ._-]{0,55}$/iD', $found->label) === 1) {
            return $found->label;
        }

        return $network ? 'network-storage' : 'data-disk';
    }

    /** @param  list<string>  $taken */
    private function freeName(string $base, array $taken): string
    {
        $taken = array_map(mb_strtolower(...), $taken);
        $name = $base;

        for ($n = 2; in_array(mb_strtolower($name), $taken, true); $n++) {
            $name = "{$base}-{$n}";
        }

        return $name;
    }

    public static function speed(ServerTestDisk $disk, ?CarbonInterface $at, ?string $server): StorageTestData
    {
        return new StorageTestData(StorageSpeed::rate($disk), $disk->writeMbps, $disk->readMbps, $disk->randomReadIops, $disk->fsyncP99Ms, $at, $server);
    }

    public function can(int $teamId, User $user): StorageCanData
    {
        $manage = $user->hasTeamPermission($teamId, Permission::ManageServers);

        return new StorageCanData($manage, $manage && $user->hasTeamPermission($teamId, Permission::ManageProjects));
    }

    /**
     * @return list<RetiredVolumeData>
     */
    public function retired(Storage|Server $on): array
    {
        $query = $on instanceof Server ? VolumeRetirement::query()->where('server_id', $on->id)->whereNull('storage_id') : VolumeRetirement::query()->where('storage_id', $on->id);

        return array_values($query->pending()->with(['server', 'storage'])->orderBy('retain_until')->orderBy('id')->limit(100)->get()
            ->map(static fn (VolumeRetirement $retirement): RetiredVolumeData => RetiredVolumeData::fromModel($retirement, $retirement->server->name))->all());
    }

    private function removeBlocked(Storage $storage): ?string
    {
        try {
            $this->use->assertUnused($storage, 'remove');
        } catch (DomainRuleViolation $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Folders under launchroom's on the disk that no volume, retirement or
     * old copy knows.
     *
     * @return list<StorageUnknownFolderData>
     */
    private function unknownFolders(Storage $storage): array
    {
        $known = [
            ...Volume::query()->where('storage_id', $storage->id)->get()->map(static fn (Volume $volume): string => $volume->dockerName())->all(),
            ...VolumeRetirement::query()->where('storage_id', $storage->id)->pending()->pluck('docker_name')->all(),
            ...VolumeCopy::query()->where('storage_id', $storage->id)->pending()->pluck('docker_name')->all(),
        ];
        $out = [];

        foreach ($storage->servers->first()->folders ?? [] as $folder) {
            if (! in_array($folder->name, $known, true)) {
                $out[] = new StorageUnknownFolderData($folder->name, $folder->sizeMb === null ? null : $folder->sizeMb * self::MIB);
            }
        }

        return $out;
    }
}
