<?php

declare(strict_types=1);

namespace App\Services\Volumes;

use App\Enums\DaemonFeature;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServiceKind;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Models\Moves\ServerMove;
use App\Models\Moves\VolumeTakeover;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use Illuminate\Database\Eloquent\Builder;

/** When several servers may use one volume, and when that can end (D170, contract-2 §4). */
final class VolumeAccessRules
{
    /** Why several servers can't use it, or null. */
    public static function refusal(ServiceInstance $instance, Volume $volume): ?string
    {
        $instance->loadMissing('service');
        $volume->loadMissing('storage.servers.server');
        $storage = $volume->storage;

        if ($instance->service->kind === ServiceKind::Database) {
            return 'A database’s files can only be used by one server at a time.';
        }

        if ($instance->service->kind === ServiceKind::Bucket) {
            return 'A Bucket serves all servers over the network already.';
        }

        if (! $storage instanceof Storage || ! $storage->isShared()) {
            return ($storage->name ?? 'The server’s built-in disk').' is attached to one server. Move the data to network storage first.';
        }

        $old = $storage->servers->filter(static fn (StorageServer $row): bool => $row->connected && ! $row->server->supportsDaemonFeature(DaemonFeature::StorageClaims))->map(static fn (StorageServer $row): string => $row->server->name)->sort()->values()->all();

        if ($old !== []) {
            return 'Update launchroom on '.implode(' and ', $old).' first.';
        }

        // The files the image starts with are copied by the first server alone.
        if ($volume->server_id === null || $instance->active_deployment_id === null) {
            return "Deploy {$instance->service->name} first.";
        }

        return self::busy($volume);
    }

    /** Why it can't go back to one server, or null. */
    public static function keepRefusal(ServiceInstance $instance, Volume $volume): ?string
    {
        $instance->loadMissing('service');
        $scale = "Scale {$instance->service->name} to one replica first.";

        if ($instance->scaling->replicas > 1 || self::running([$instance->id])->count() > 1) {
            return $scale;
        }

        $servers = self::servers($volume);

        return count($servers) > 1
            ? 'Its services run on '.implode(' and ', Server::query()->whereKey($servers)->orderBy('name')->get()->map(static fn (Server $server): string => $server->name)->all()).'. Run them on one server first.'
            : self::busy($volume);
    }

    /**
     * Where the services that mount it run, its owner's and others' (D73).
     *
     * @return list<int>
     */
    public static function servers(Volume $volume): array
    {
        /** @var list<int> $ids */
        $ids = self::running([$volume->service_instance_id, ...MountedVolumes::borrowerIds($volume)])->distinct()->orderBy('server_id')->pluck('server_id')->all();

        return $ids;
    }

    /**
     * Without what an earlier version left behind and has stopped.
     *
     * @param  list<int>  $instances
     * @return Builder<Placement>
     */
    private static function running(array $instances): Builder
    {
        return Placement::query()->whereIn('service_instance_id', $instances)
            ->whereNot(static fn (Builder $over) => $over->where('role', WorkloadRole::Draining->value)->whereIn('phase', [WorkloadPhase::Exited->value, WorkloadPhase::Removed->value]));
    }

    private static function busy(Volume $volume): ?string
    {
        $takeover = VolumeTakeover::query()->open()->where('volume_id', $volume->id)->with('from')->first();

        return match (true) {
            $takeover instanceof VolumeTakeover => "Waiting to make sure {$takeover->from->name} has stopped.",
            ServerMove::query()->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->whereHas('items', static fn (Builder $item) => $item->where('service_instance_id', $volume->service_instance_id))->exists() => 'This service is moving to another server. Try again once the move has finished.',
            default => StagedVolumes::busy($volume),
        };
    }
}
