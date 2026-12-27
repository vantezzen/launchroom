<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\ProtocolDocument;
use App\Data\Protocol\ProtocolJson;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/**
 * The signed desired state of one server (protocol/schema/v1/node-state.json).
 * Ambassadors and the mesh allow-list come from App\Services\NodeStates\MeshLinks
 * (docs/05 §3); both are empty without the mesh.
 */
final class NodeState extends Data implements ProtocolDocument
{
    /**
     * @param  list<NetworkSpec>  $networks
     * @param  list<VolumeSpec>  $volumes
     * @param  list<WorkloadSpec>  $workloads
     * @param  list<AmbassadorSpec>  $ambassadors
     * @param  list<RouteSpec>  $routes
     * @param  list<MeshAllowRule>  $meshAllow
     * @param  list<VolumeDeletion>  $deleteVolumes
     * @param  list<HibernationGroupSpec>  $hibernation
     * @param  list<CronRequestSpec>  $cronRequests
     * @param  list<StaticSiteSpec>  $staticSites
     * @param  list<BucketMirrorSpec>  $bucketMirrors
     * @param  list<StorageSpec>  $storages
     * @param  list<string>  $goneServers
     * @param  list<VolumeTakenOver>  $takenOver
     */
    public function __construct(
        public string $serverId,
        public int $version,
        public CarbonImmutable $issuedAt,
        public SystemSpec $system,
        public array $networks = [],
        public array $volumes = [],
        public array $workloads = [],
        public array $ambassadors = [],
        public array $routes = [],
        public array $meshAllow = [],
        public array $deleteVolumes = [],
        public ?IngressSpec $ingress = null,
        /** Groups that may hibernate (docs/24; feature hibernation, App\Services\NodeStates\HibernationGroups). */
        public array $hibernation = [],
        /** Request-path crons (D139; feature cronRequest, rendered only for servers that have it). */
        public array $cronRequests = [],
        /** Static sites this edge keeps on disk (D149; feature edgeStatic, App\Services\NodeStates\StaticSites). */
        public array $staticSites = [],
        /** Standby copies of Bucket services whose primary runs here (D160; feature bucketMirror, App\Services\NodeStates\BucketStandbys). */
        public array $bucketMirrors = [],
        /** Extra disks and network shares volumes live on (D170; feature storage, rendered only for servers that have it). */
        public array $storages = [],
        /** Removed or replaced servers whose claims on a storage count no more (D170; feature storageClaims, App\Services\Storage\StorageClaims). */
        public array $goneServers = [],
        /** Databases a person moved to another server while this one was off (D170; feature storageClaims). */
        public array $takenOver = [],
    ) {}

    public function toProtocol(): array
    {
        return [
            'apiVersion' => self::API_VERSION,
            'kind' => 'NodeState',
            'serverId' => $this->serverId,
            'version' => $this->version,
            'issuedAt' => ProtocolJson::time($this->issuedAt),
            ...$this->content(),
        ];
    }

    /**
     * Everything except the envelope, version and issue time.
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        return $this->body(
            array_map(static fn (WorkloadSpec $workload): array => $workload->toProtocol(), $this->workloads),
            $this->system->toProtocol(),
            $this->ingress?->toProtocol(),
            array_map(static fn (RouteSpec $route): array => $route->toProtocol(), $this->routes),
            array_map(static fn (CronRequestSpec $cron): array => $cron->toProtocol(), $this->cronRequests),
        );
    }

    /**
     * The content with sealed envs replaced by their stable fingerprints:
     * two renders with equal fingerprint content need no new version
     * (sealing is randomized).
     *
     * @return array<string, mixed>
     */
    public function fingerprintContent(): array
    {
        return $this->body(
            array_map(static fn (WorkloadSpec $workload): array => $workload->toFingerprint(), $this->workloads),
            $this->system->toFingerprint(),
            $this->ingress?->toFingerprint(),
            array_map(static fn (RouteSpec $route): array => $route->toFingerprint(), $this->routes),
            array_map(static fn (CronRequestSpec $cron): array => $cron->toFingerprint(), $this->cronRequests),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $workloads
     * @param  array<string, mixed>  $system
     * @param  array<string, mixed>|null  $ingress
     * @param  list<array<string, mixed>>  $routes
     * @param  list<array<string, mixed>>  $cronRequests
     * @return array<string, mixed>
     */
    private function body(array $workloads, array $system, ?array $ingress, array $routes, array $cronRequests): array
    {
        $body = [
            'system' => $system,
            'networks' => array_map(static fn (NetworkSpec $network): array => $network->toProtocol(), $this->networks),
            'volumes' => array_map(static fn (VolumeSpec $volume): array => $volume->toProtocol(), $this->volumes),
            'workloads' => $workloads,
            'ambassadors' => array_map(static fn (AmbassadorSpec $ambassador): array => $ambassador->toProtocol(), $this->ambassadors),
            'routes' => $routes,
            'firewall' => ['meshAllow' => array_map(static fn (MeshAllowRule $rule): array => $rule->toProtocol(), $this->meshAllow)],
        ];

        // Optional (strict decoding: only sent when there is something to delete).
        if ($this->deleteVolumes !== []) {
            $body['deleteVolumes'] = array_map(static fn (VolumeDeletion $deletion): array => $deletion->toProtocol(), $this->deleteVolumes);
        }

        // Only when something may hibernate (feature hibernation, docs/24 §4.1).
        if ($this->hibernation !== []) {
            $body['hibernation'] = ['groups' => array_map(static fn (HibernationGroupSpec $group): array => $group->toProtocol(), $this->hibernation)];
        }

        // Only when a request-path cron runs here (feature cronRequest, D139).
        if ($cronRequests !== []) {
            $body['cronRequests'] = $cronRequests;
        }

        // Edges only, and only when a static site is served or kept (feature edgeStatic, D149).
        if ($this->staticSites !== []) {
            $body['staticSites'] = array_map(static fn (StaticSiteSpec $site): array => $site->toProtocol(), $this->staticSites);
        }

        // Only when a Bucket service's copy is kept in sync from here (feature bucketMirror, D160).
        if ($this->bucketMirrors !== []) {
            $body['bucketMirrors'] = array_map(static fn (BucketMirrorSpec $mirror): array => $mirror->toProtocol(), $this->bucketMirrors);
        }

        // Only when the server has a storage besides Docker's built-in disk (feature storage, D170).
        if ($this->storages !== []) {
            $body['storages'] = array_map(static fn (StorageSpec $storage): array => $storage->toProtocol(), $this->storages);
        }

        // Only when a removed server used a storage this one uses too (feature storageClaims, D170).
        if ($this->goneServers !== []) {
            $body['goneServers'] = $this->goneServers;
        }

        if ($this->takenOver !== []) {
            $body['takenOver'] = array_map(static fn (VolumeTakenOver $taken): array => $taken->toProtocol(), $this->takenOver);
        }

        // Edge servers only, and only when there is something to configure (docs/05 §5).
        if ($ingress !== null && $ingress !== []) {
            $body['ingress'] = $ingress;
        }

        return $body;
    }
}
