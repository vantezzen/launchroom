<?php

declare(strict_types=1);

namespace App\Services\Moves;

use App\Data\Moves\HandoverPlanData;
use App\Data\Moves\HandoverServiceData;
use App\Data\Moves\HandoverTargetData;
use App\Data\Servers\DeviceData;
use App\Data\Services\DatabaseSource;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\DaemonFeature;
use App\Enums\Moves\MoveImagePlatform;
use App\Enums\Moves\MoveItemKind;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\VolumeCopyStatus;
use App\Enums\VolumeRetirementStatus;
use App\Models\Backups\BackupDestination;
use App\Models\Backups\BackupRun;
use App\Models\Buckets\BucketStandby;
use App\Models\Moves\ServerMove;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Scheduling\SchedulableServer;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Deployments\Placer;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\StorageMovePlan;
use App\Support\Canvas\ServiceGlyph;
use App\Support\Protocol\Limits;
use App\Support\Refusal;
use App\Support\ServerPlatform;
use App\Support\Servers\HostRoleLimits;
use App\Support\Storage\StorageWords;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether data can change its server without being copied (D170, docs/14
 * §13.8): a disk with every service on it, or one service on storage both
 * servers see. The dialog shows the answer and StartStorageServerMove asks
 * again under a lock.
 */
final readonly class HandoverPlanner
{
    public function __construct(
        private MovePlanner $moves,
        private MoveImages $images,
        private StorageMovePlan $services,
        private Placer $placer,
    ) {}

    public function disk(Storage $storage, ?Server $target, ?ServerMove $parent = null): HandoverPlanData
    {
        $source = $storage->owner;
        $services = $source instanceof Server ? HandoverServices::onDisk($storage, $source->id) : [];
        $targets = $source instanceof Server ? $this->others($source) : [];
        $blockers = $this->diskBlockers($storage, $source, $parent);

        if ($source instanceof Server && $target instanceof Server) {
            $blockers = [...$blockers, ...$this->diskTarget($target), ...$this->common($services, $source, $target, $parent)];

            foreach ($services as $instance) {
                $other = $instance->volumes->first(static fn (Volume $volume): bool => $volume->server_id === $source->id && $volume->storage_id !== $storage->id);

                if ($other instanceof Volume) {
                    $place = $other->storage->name ?? "{$source->name}’s built-in disk";
                    $blockers[] = "{$instance->service->name} also keeps data on {$place}. Move that data to {$storage->name} first, or move {$instance->service->name} with a copy.";
                }
            }
        }

        return $this->result($storage, $source, $target, $targets, $services, $blockers, "If {$source?->name} is still running with this disk, both servers write to it and the data is destroyed.");
    }

    /**
     * Why a disk on its way can't go to $target instead. Its services are held already.
     *
     * @return list<string>
     */
    public function redirected(Storage $storage, Server $target, ServerMove $move): array
    {
        $source = $storage->owner;

        return $source instanceof Server
            ? array_values(array_unique([...$this->diskTarget($target), ...$this->common(HandoverServices::onDisk($storage, $source->id), $source, $target, $move)]))
            : ["{$storage->name} belongs to no server."];
    }

    public function service(ServiceInstance $instance, ?Server $target): HandoverPlanData
    {
        $instance->loadMissing(['service', 'volumes.storage']);
        $volume = $instance->volumes->first(static fn (Volume $volume): bool => $volume->server_id !== null && $volume->storage?->isShared() === true);
        $storage = $volume?->storage;
        $source = $volume?->server;

        if (! $storage instanceof Storage || ! $source instanceof Server) {
            return new HandoverPlanData('', '', null, [], [], ["The data of {$instance->service->name} isn’t on storage that several servers can use."], false, false, null);
        }

        $services = HandoverServices::together($instance, $source->id);
        $seen = StorageServer::query()->where('storage_id', $storage->id)->where('connected', true)->pluck('server_id')->all();
        $targets = array_values(array_filter($this->others($source), static fn (Server $server): bool => in_array($server->id, $seen, true)));
        $blockers = [];

        if ($target instanceof Server) {
            foreach ($services as $moving) {
                foreach ($moving->volumes->where('server_id', $source->id) as $kept) {
                    if ($kept->storage?->isShared() !== true) {
                        $blockers[] = "{$moving->service->name} also keeps data on ".($kept->storage->name ?? "{$source->name}’s built-in disk").". Move that data to {$storage->name} first, or move {$moving->service->name} with a copy.";
                    } elseif (StorageServer::query()->where('storage_id', $kept->storage_id)->where('server_id', $target->id)->where('connected', true)->value('state') !== StorageState::Ready) {
                        $blockers[] = "{$kept->storage->name} isn’t available on {$target->name} right now.";
                    }
                }
            }

            $blockers = [...$blockers, ...$this->common($services, $source, $target)];
        }

        return $this->result($storage, $source, $target, $targets, $services, $blockers, "If {$source->name} is still running, both servers write to the same files and the data is destroyed. launchroom can only stop {$instance->service->name} there once {$source->name} reaches the dashboard or the storage again.");
    }

    /**
     * Whether the source can be left out: it is online and says itself that
     * the disk is gone, or a person has to say it.
     */
    public static function gone(Storage $storage, Server $source): bool
    {
        return $source->status === ServerStatus::Online
            && StorageServer::query()->where('storage_id', $storage->id)->where('server_id', $source->id)->where('state', StorageState::Missing->value)->exists();
    }

    /**
     * @param  list<Server>  $targets
     * @param  list<ServiceInstance>  $services
     * @param  list<string>  $blockers
     */
    private function result(Storage $storage, ?Server $source, ?Server $target, array $targets, array $services, array $blockers, string $warning): HandoverPlanData
    {
        $backups = BackupRun::query()
            ->whereIn('service_instance_id', array_map(static fn (ServiceInstance $instance): int => $instance->id, $services))
            ->where('status', BackupRunStatus::Succeeded->value)
            ->groupBy('service_instance_id')
            ->selectRaw('service_instance_id, max(finished_at) as finished_at')
            ->get()
            ->mapWithKeys(static fn (BackupRun $run): array => [(int) $run->service_instance_id => $run->finished_at?->toIso8601String()]);
        $off = $source instanceof Server && $source->status !== ServerStatus::Online;
        $platform = $target instanceof Server ? ServerPlatform::of($target) : null;

        return new HandoverPlanData(
            $storage->name,
            $source->name ?? 'another server',
            $target?->public_id,
            array_map(static fn (Server $server): HandoverTargetData => new HandoverTargetData($server->public_id, $server->name, $server->status === ServerStatus::Online ? null : 'Offline', DeviceData::fromServer($server)), $targets),
            array_map(fn (ServiceInstance $instance): HandoverServiceData => new HandoverServiceData(
                $instance->public_id,
                $instance->service->name,
                ServiceGlyph::forInstance($instance),
                "{$instance->environment->project->name} / {$instance->environment->name}",
                match (true) {
                    $instance->stopped_at !== null => 'Stays stopped',
                    $platform !== null && $this->moves->needsRebuild($instance, $platform) => "Built again for {$platform}",
                    default => null,
                },
                $backups->get($instance->id),
            ), $services),
            array_values(array_unique($blockers)),
            ! $off && $source instanceof Server && BackupDestination::defaultFor($source->team_id) instanceof BackupDestination,
            $off,
            $off ? $warning : null,
        );
    }

    /**
     * @return list<string>
     */
    private function diskBlockers(Storage $storage, ?Server $source, ?ServerMove $parent): array
    {
        $running = match (true) {
            VolumeCopy::query()->where('storage_id', $storage->id)->where('status', VolumeCopyStatus::Requested->value)->exists(),
            VolumeRetirement::query()->where('storage_id', $storage->id)->where('status', VolumeRetirementStatus::Requested->value)->exists() => 'data is being deleted',
            $storage->testTask?->status->isTerminal() === false => 'a speed test',
            default => null,
        };

        return array_values(array_filter([
            $storage->isShared() || $storage->kind !== StorageKind::Disk || ! $source instanceof Server ? "{$storage->name} isn’t a disk launchroom can take along. Move its services with a copy." : null,
            ServerMove::query()->where('storage_id', $storage->id)->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->exists() ? "{$storage->name} is already moving to another server." : null,
            $running === null ? null : "Something is still running on {$storage->name}: {$running}.",
            $source instanceof Server && ! $parent instanceof ServerMove && $this->moves->openMove($source) instanceof ServerMove ? "{$source->name} is already part of a move." : null,
        ]));
    }

    /**
     * @return list<string>
     */
    private function diskTarget(Server $target): array
    {
        return array_values(array_filter([
            DeclaredStorages::supported($target) ? null : StorageWords::unavailableHint($target->name, $target->storage_unavailable).'.',
            StorageServer::query()->where('server_id', $target->id)->whereHas('storage', static fn (Builder $used) => $used->current())->count() >= Limits::STORAGES
                ? "{$target->name} already uses ".Limits::STORAGES.' storages.' : null,
        ]));
    }

    /**
     * @param  list<ServiceInstance>  $services
     * @return list<string>
     */
    private function common(array $services, Server $source, Server $target, ?ServerMove $parent = null): array
    {
        $online = $source->status === ServerStatus::Online;
        $from = ServerPlatform::of($source);
        $to = ServerPlatform::of($target);
        $out = [
            $target->id === $source->id || $target->team_id !== $source->team_id ? 'Pick another server of the same team.' : null,
            $target->status === ServerStatus::Online ? null : "{$target->name} must be online.",
            $target->supportsDaemonFeature(DaemonFeature::StorageClaims) ? null : "Update launchroom on {$target->name} first.",
            $online && ! $source->supportsDaemonFeature(DaemonFeature::StorageClaims) ? "Update launchroom on {$source->name} first." : null,
            HostRoleLimits::refusal($target, ServerRole::Runtime) !== null ? "{$target->name} can’t run apps: ".HostRoleLimits::refusal($target, ServerRole::Runtime) : null,
            $target->hasRole(ServerRole::Runtime) ? null : "{$target->name} doesn’t run apps. Turn on Run apps in its settings first.",
            ! $parent instanceof ServerMove && $this->moves->openMove($target) instanceof ServerMove ? "{$target->name} is already part of a move." : null,
            $this->moves->networkBlocker($target),
        ];
        $memory = 0;

        foreach ($services as $instance) {
            $name = $instance->service->name;
            // A dead server's runs can't end, and a new one can't start there.
            $busy = $online && $instance->active_deployment_id !== null && $instance->volumes->isNotEmpty() && ! $parent instanceof ServerMove ? $this->services->busy($instance) : null;
            $out[] = $busy instanceof Refusal ? $busy->message : null;
            $out[] = BucketStandby::query()->where('service_instance_id', $instance->id)->where('server_id', $target->id)->exists() ? "{$name} already keeps its standby copy on {$target->name}. Turn off the standby first." : null;

            if ($from !== null && $to !== null && $from !== $to) {
                $out[] = DatabaseWorkloads::source($instance) instanceof DatabaseSource
                    ? "{$name} was created on {$from}. Its files don’t work on {$target->name} ({$to}). Move it with a copy instead."
                    : $this->imageProblem($instance, $target, $to);
            }

            if ($instance->stopped_at === null) {
                $memory += Placement::query()->present()->where('service_instance_id', $instance->id)->where('server_id', $source->id)->get()
                    ->sum(fn (Placement $placement): int => $this->placer->expectedMemoryMb($instance, $placement->memory_mb));
            }
        }

        $free = array_find($this->placer->servers($target->team_id), static fn (SchedulableServer $server): bool => $server->id === $target->id)?->availableMemoryMb;
        $out[] = $free !== null && $memory > $free ? "{$target->name} has ".max(0, $free)." MB of memory free, but these services need about {$memory} MB." : null;
        $out[] = $this->moves->buildBlocker($source, $target, $to, services: array_map(static fn (ServiceInstance $instance): array => ['instance' => $instance, 'kind' => MoveItemKind::InPlace, 'expectedBytes' => null], $services));

        return array_values(array_filter($out, is_string(...)));
    }

    private function imageProblem(ServiceInstance $instance, Server $target, string $platform): ?string
    {
        $answer = $this->images->platform($instance, $platform);

        return in_array($answer, [MoveImagePlatform::Missing, MoveImagePlatform::Unreachable], true) ? $this->images->platformProblem($answer, $instance, $target) : null;
    }

    /**
     * @return list<Server>
     */
    private function others(Server $source): array
    {
        return array_values(Server::query()
            ->where('team_id', $source->team_id)
            ->approved()
            ->notRevoked()
            ->whereKeyNot($source->id)
            ->whereNull('replaced_by_server_id')
            ->orderBy('name')
            ->get()
            ->all());
    }
}
