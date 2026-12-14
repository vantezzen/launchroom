<?php

declare(strict_types=1);

namespace App\Services\Buckets;

use App\Data\Buckets\BucketCopyServerData;
use App\Data\Services\BucketSource;
use App\Enums\EnvironmentKind;
use App\Enums\NodeStateField;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Models\Buckets\BucketStandby;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\NodeStates\BucketStandbys;
use App\Services\NodeStates\FeatureGate;
use App\Services\NodeStates\MeshLinks;
use App\Support\Network\Mesh;

/**
 * Where a Bucket service's standby copy can live (D160, docs/14 §17): one
 * reason for the instance (a preview, files at a provider, nothing deployed
 * yet, an older launchroomd, no private network) and one per other server
 * of the team (offline, doesn't run apps, older launchroomd, not on the
 * private network, too little disk for the bucket's size + 10 % + 1 GiB).
 * Reads only; KeepBucketCopy and the settings page share it.
 */
final readonly class BucketCopyEligibility
{
    public function __construct(
        private MeshLinks $meshLinks,
    ) {}

    /** Why this instance can't keep a copy; null when it can (then pick a server). */
    public function instanceReason(ServiceInstance $instance): ?string
    {
        $instance->loadMissing(['service', 'environment', 'allVolumes']);

        if (! $instance->service->source instanceof BucketSource) {
            return 'Only Bucket services keep a copy on another server.';
        }

        if ($instance->environment->kind === EnvironmentKind::Preview) {
            return 'Previews don’t keep a copy on another server.';
        }

        if ($instance->storedAtProvider() || $instance->bucketBacking()->exists()) {
            return 'A provider keeps these files, so there is no copy on another server.';
        }

        $primary = $this->primaryServer($instance);

        if (! $primary instanceof Server) {
            return 'Deploy the bucket first, then keep a copy of its files.';
        }

        if (! $this->meshLinks->active() || Mesh::ip($primary->mesh_ip) === null) {
            return 'Turn on the private network between your servers to keep a copy.';
        }

        if (! FeatureGate::accepts($primary, NodeStateField::BucketMirrors)) {
            return "Update launchroom on {$primary->name} to keep a copy.";
        }

        return null;
    }

    /**
     * The team's other servers, each with whether the copy can live there.
     *
     * @return list<BucketCopyServerData>
     */
    public function servers(ServiceInstance $instance): array
    {
        $instance->loadMissing(['allVolumes']);
        $primary = $this->primaryServer($instance);
        $volumeServers = $this->volumeServerIds($instance);
        $sizeMb = $primary instanceof Server ? $this->sizeMb($instance, $primary) : null;
        $needMb = $sizeMb === null ? null : (int) ceil($sizeMb * 1.1) + 1024;
        $out = [];

        $servers = Server::query()
            ->where('team_id', $instance->team_id)
            ->approved()
            ->orderBy('name')
            ->get();

        foreach ($servers as $server) {
            if (($primary instanceof Server && $server->id === $primary->id) || in_array($server->id, $volumeServers, true)) {
                continue;
            }

            $free = $this->freeMb($server);
            $out[] = new BucketCopyServerData(
                id: $server->public_id,
                name: $server->name,
                eligible: ($reason = $this->serverReason($server, $needMb, $free)) === null,
                reason: $reason,
                needMb: $needMb,
                freeMb: $free,
            );
        }

        return $out;
    }

    /** Why the copy can't live on $server; null when it can. */
    public function serverReason(Server $server, ?int $needMb, ?int $freeMb): ?string
    {
        return match (true) {
            $server->status !== ServerStatus::Online => "{$server->name} is offline.",
            ! $server->hasRole(ServerRole::Runtime) => "{$server->name} doesn’t run apps.",
            ! FeatureGate::accepts($server, NodeStateField::BucketMirrors) => "Update launchroom on {$server->name} first.",
            Mesh::ip($server->mesh_ip) === null => "{$server->name} isn’t on the private network yet.",
            $needMb !== null && $freeMb !== null && $freeMb < $needMb => "{$server->name} has too little free disk.",
            default => null,
        };
    }

    /** The server the bucket runs on (its serving placement), or where its volume lives. */
    public function primaryServer(ServiceInstance $instance): ?Server
    {
        $placement = BucketStandbys::primaryPlacement($instance);

        return $placement?->server;
    }

    /**
     * The bucket's size on its server's last disk breakdown (its volumes), in MB; null when unknown.
     */
    public function sizeMb(ServiceInstance $instance, Server $server): ?int
    {
        $breakdown = $server->host_status?->health?->disk;

        if ($breakdown === null) {
            return null;
        }

        $ids = $instance->allVolumes->filter(static fn (Volume $volume): bool => $volume->removed_at === null)->map(static fn (Volume $volume): string => $volume->public_id)->all();
        $size = null;

        foreach ($breakdown->volumes as $volume) {
            if (in_array($volume->id, $ids, true)) {
                $size = ($size ?? 0) + $volume->sizeMb;
            }
        }

        return $size;
    }

    public function freeMb(Server $server): ?int
    {
        $health = $server->host_status?->health;

        if ($health === null) {
            return null;
        }

        return ($health->dockerDisk ?? $health->dataDisk)?->freeMb;
    }

    /**
     * @return list<int>
     */
    private function volumeServerIds(ServiceInstance $instance): array
    {
        return array_values(array_unique(array_filter(
            $instance->allVolumes->filter(static fn (Volume $volume): bool => $volume->removed_at === null)->map(static fn (Volume $volume): ?int => $volume->server_id)->all(),
            is_int(...),
        )));
    }

    /** The instance's copy, if any (fresh from the database). */
    public static function standby(ServiceInstance $instance): ?BucketStandby
    {
        return BucketStandby::query()->where('service_instance_id', $instance->id)->with(['server', 'failedOverFrom'])->first();
    }
}
