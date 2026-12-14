<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use Spatie\LaravelData\Data;

/**
 * NodeState `workloads[]`: one container (one replica of one deployment).
 *
 * `sealedEnv` is the base64 crypto_box_seal of the WorkloadEnv document;
 * sealing is randomized, so `envFingerprint` (stable per deployment) stands
 * in for it when hashing content to decide whether a new version is needed.
 */
final class WorkloadSpec extends Data
{
    /**
     * @param  list<string>|null  $command
     * @param  list<string>|null  $args
     * @param  list<string>|null  $capabilities
     * @param  list<array{network: string, aliases: list<string>}>  $networks
     * @param  list<array{volume: string, target: string, readOnly?: bool, initOwner?: array{uid: int, gid: int}}>|null  $mounts  initOwner: feature `volumeInitOwner`
     */
    public function __construct(
        public string $id,
        public string $service,
        public string $environment,
        public string $deployment,
        public string $image,
        public string $sealedEnv,
        public string $envFingerprint,
        public float $cpus,
        public int $memoryMb,
        public int $pids,
        public array $networks,
        public string $role,
        public ?array $command = null,
        public ?array $args = null,
        public ?int $port = null,
        public ?HealthSpec $health = null,
        public ?array $capabilities = null,
        public ?array $mounts = null,
        public string $restart = 'unless-stopped',
        public ?string $drainUntil = null,
        /** Mesh-published port on the server's mesh IP (docs/05 §3), null = not published. */
        public ?int $publishOnMesh = null,
        /** Ship the container's logs continuously (runtime log retention); never changes the container. */
        public bool $shipLogs = false,
        /**
         * Point-in-time recovery (docs/14 §10.2): `{directory, destination, tags, interval}`;
         * `destination.credentials.sealed` is randomized, so `walArchiveFingerprint`
         * stands in for it when hashing.
         *
         * @var array<string, mixed>|null
         */
        public ?array $walArchive = null,
        public ?string $walArchiveFingerprint = null,
        /**
         * How the container is stopped (daemon feature `stopSpec`, D42).
         *
         * @var array{signal: string, timeout: string, noInit?: bool}|null
         */
        public ?array $stop = null,
        /**
         * A scheduled cron service (daemon feature `cronSchedule`): launchroomd
         * starts the created container at every due minute (docs/04 §1).
         *
         * `timeoutSeconds` (daemon feature `cronTimeout`, D131) stops a run
         * still going after that long.
         *
         * @var array{cron: string, timeZone: string, timeoutSeconds?: int}|null
         */
        public ?array $schedule = null,
        /**
         * Config files written read-only into the container before it
         * starts (daemon feature `configFiles`, D65).
         *
         * @var list<array{path: string, content: string}>|null
         */
        public ?array $files = null,
        /** /dev/shm in MB (daemon feature `runtimeOptions`, D130); null: Docker's default. */
        public ?int $shmSizeMb = null,
        /**
         * In-memory folders (daemon feature `runtimeOptions`, D130).
         *
         * @var list<array{target: string, sizeMb: int}>|null
         */
        public ?array $tmpfs = null,
        /** The container user, a name or uid[:gid] (daemon feature `runtimeOptions`, D130). */
        public ?string $user = null,
        /**
         * More container ports published on the mesh IP next to
         * `publishOnMesh` (daemon feature `meshExtraPorts`, D137).
         *
         * @var list<array{target: int, port: int}>|null
         */
        public ?array $publishOnMeshExtra = null,
        /**
         * A Bucket service's buckets, created by launchroomd through the S3
         * API once the container runs (daemon feature `bucketService`, D144).
         *
         * @var array{port: int, accessKeyEnv: string, secretKeyEnv: string, region: string, buckets: list<array{name: string, public?: bool}>}|null
         */
        public ?array $buckets = null,
        /**
         * A Meilisearch service's API keys, created by launchroomd through
         * the keys API once the container runs (daemon feature
         * `meilisearch`, D161).
         *
         * @var array{port: int, masterKeyEnv: string, keys: list<array{uid: string, access: string}>}|null
         */
        public ?array $meilisearch = null,
    ) {}

    /**
     * @return array{volume: string, target: string, readOnly?: bool, initOwner?: array{uid: int, gid: int}}
     */
    private static function mountFromProtocol(object $mount): array
    {
        $out = ['volume' => Wire::string($mount, 'volume'), 'target' => Wire::string($mount, 'target')];

        if (($mount->readOnly ?? false) === true) {
            $out['readOnly'] = true;
        }

        if (is_object($mount->initOwner ?? null)) {
            $out['initOwner'] = ['uid' => Wire::int($mount->initOwner, 'uid'), 'gid' => Wire::int($mount->initOwner, 'gid')];
        }

        return $out;
    }

    public static function fromProtocol(object $wire): self
    {
        $resources = Wire::object($wire, 'resources') ?? new \stdClass;
        $health = Wire::object($wire, 'health');
        $mounts = is_array($wire->mounts ?? null) ? Wire::objects($wire, 'mounts') : null;

        return new self(
            id: Wire::string($wire, 'id'),
            service: Wire::string($wire, 'service'),
            environment: Wire::string($wire, 'environment'),
            deployment: Wire::string($wire, 'deployment'),
            image: Wire::string($wire, 'image'),
            sealedEnv: Wire::string(Wire::object($wire, 'env') ?? new \stdClass, 'sealed'),
            envFingerprint: '',
            cpus: Wire::float($resources, 'cpus'),
            memoryMb: Wire::int($resources, 'memoryMb'),
            pids: Wire::int($resources, 'pids'),
            networks: array_map(static fn (object $network): array => ['network' => Wire::string($network, 'network'), 'aliases' => Wire::strings($network, 'aliases') ?? []], Wire::objects($wire, 'networks')),
            role: Wire::string($wire, 'role'),
            command: Wire::strings($wire, 'command'),
            args: Wire::strings($wire, 'args'),
            port: Wire::nullableInt($wire, 'port'),
            health: $health === null ? null : HealthSpec::fromProtocol($health),
            capabilities: Wire::strings($wire, 'capabilities'),
            mounts: $mounts === null ? null : array_map(self::mountFromProtocol(...), $mounts),
            restart: Wire::nullableString($wire, 'restart') ?? 'unless-stopped',
            drainUntil: Wire::nullableString($wire, 'drainUntil'),
            publishOnMesh: ($mesh = Wire::object($wire, 'publishOnMesh')) === null ? null : Wire::int($mesh, 'port'),
            shipLogs: ($wire->shipLogs ?? false) === true,
            walArchive: is_object($wire->walArchive ?? null) ? self::objectToArray($wire->walArchive) : null,
            stop: ($stop = Wire::object($wire, 'stop')) === null ? null : [
                'signal' => Wire::string($stop, 'signal'),
                'timeout' => Wire::string($stop, 'timeout'),
                ...(($stop->noInit ?? false) === true ? ['noInit' => true] : []),
            ],
            schedule: ($schedule = Wire::object($wire, 'schedule')) === null ? null : [
                'cron' => Wire::string($schedule, 'cron'),
                'timeZone' => Wire::string($schedule, 'timeZone'),
                ...(is_int($schedule->timeoutSeconds ?? null) ? ['timeoutSeconds' => $schedule->timeoutSeconds] : []),
            ],
            files: is_array($wire->files ?? null)
                ? array_map(static fn (object $file): array => ['path' => Wire::string($file, 'path'), 'content' => Wire::string($file, 'content')], Wire::objects($wire, 'files'))
                : null,
            shmSizeMb: is_int($wire->shmSizeMb ?? null) && $wire->shmSizeMb > 0 ? $wire->shmSizeMb : null,
            tmpfs: is_array($wire->tmpfs ?? null)
                ? array_map(static fn (object $tmpfs): array => ['target' => Wire::string($tmpfs, 'target'), 'sizeMb' => Wire::int($tmpfs, 'sizeMb')], Wire::objects($wire, 'tmpfs'))
                : null,
            user: Wire::nullableString($wire, 'user'),
            publishOnMeshExtra: $mesh === null || ! is_array($mesh->extra ?? null) ? null : array_map(static fn (object $extra): array => ['target' => Wire::int($extra, 'target'), 'port' => Wire::int($extra, 'port')], Wire::objects($mesh, 'extra')),
            buckets: ($buckets = Wire::object($wire, 'buckets')) === null ? null : [
                'port' => Wire::int($buckets, 'port'),
                'accessKeyEnv' => Wire::string($buckets, 'accessKeyEnv'),
                'secretKeyEnv' => Wire::string($buckets, 'secretKeyEnv'),
                'region' => Wire::string($buckets, 'region'),
                'buckets' => array_map(static fn (object $bucket): array => [
                    'name' => Wire::string($bucket, 'name'),
                    ...(($bucket->public ?? false) === true ? ['public' => true] : []),
                ], Wire::objects($buckets, 'buckets')),
            ],
            meilisearch: ($meili = Wire::object($wire, 'meilisearch')) === null ? null : [
                'port' => Wire::int($meili, 'port'),
                'masterKeyEnv' => Wire::string($meili, 'masterKeyEnv'),
                'keys' => array_map(static fn (object $key): array => ['uid' => Wire::string($key, 'uid'), 'access' => Wire::string($key, 'access')], Wire::objects($meili, 'keys')),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function objectToArray(object $value): array
    {
        /** @var array<string, mixed> $array */
        $array = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);

        return $array;
    }

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return $this->wire(['sealed' => $this->sealedEnv], $this->walArchive);
    }

    /**
     * The wire shape with the sealed env replaced by its stable fingerprint.
     *
     * @return array<string, mixed>
     */
    public function toFingerprint(): array
    {
        $wal = $this->walArchive;

        if (is_array($wal) && is_array($wal['destination'] ?? null)) {
            $wal['destination']['credentials'] = ['fingerprint' => $this->walArchiveFingerprint ?? ''];
        }

        return $this->wire(['fingerprint' => $this->envFingerprint], $wal);
    }

    /**
     * @param  array<string, string>  $env
     * @param  array<string, mixed>|null  $walArchive
     * @return array<string, mixed>
     */
    private function wire(array $env, ?array $walArchive): array
    {
        $wire = [
            'id' => $this->id,
            'service' => $this->service,
            'environment' => $this->environment,
            'deployment' => $this->deployment,
            'image' => $this->image,
        ];

        if ($this->command !== null) {
            $wire['command'] = $this->command;
        }

        if ($this->args !== null) {
            $wire['args'] = $this->args;
        }

        $wire['env'] = $env;

        if ($this->port !== null) {
            $wire['port'] = $this->port;
        }

        if ($this->health instanceof HealthSpec) {
            $wire['health'] = $this->health->toProtocol();
        }

        // JSON_PRESERVE_ZERO_FRACTION isn't used for the wire; 1.0 encodes as 1, which the schema accepts.
        $wire['resources'] = ['cpus' => $this->cpus, 'memoryMb' => $this->memoryMb, 'pids' => $this->pids];

        if ($this->capabilities !== null) {
            $wire['capabilities'] = $this->capabilities;
        }

        $wire['networks'] = $this->networks;

        if ($this->mounts !== null) {
            $wire['mounts'] = $this->mounts;
        }

        if ($this->publishOnMesh !== null) {
            $wire['publishOnMesh'] = ['port' => $this->publishOnMesh, ...($this->publishOnMeshExtra === null || $this->publishOnMeshExtra === [] ? [] : ['extra' => $this->publishOnMeshExtra])];
        }

        $wire['restart'] = $this->restart;
        $wire['role'] = $this->role;

        if ($this->drainUntil !== null) {
            $wire['drainUntil'] = $this->drainUntil;
        }

        if ($this->shipLogs) {
            $wire['shipLogs'] = true;
        }

        if ($walArchive !== null) {
            $wire['walArchive'] = $walArchive;
        }

        if ($this->stop !== null) {
            $wire['stop'] = $this->stop;
        }

        if ($this->files !== null) {
            $wire['files'] = $this->files;
        }

        if ($this->schedule !== null) {
            $wire['schedule'] = $this->schedule;
        }

        if ($this->shmSizeMb !== null) {
            $wire['shmSizeMb'] = $this->shmSizeMb;
        }

        if ($this->tmpfs !== null && $this->tmpfs !== []) {
            $wire['tmpfs'] = $this->tmpfs;
        }

        if ($this->user !== null) {
            $wire['user'] = $this->user;
        }

        if ($this->buckets !== null) {
            $wire['buckets'] = $this->buckets;
        }

        if ($this->meilisearch !== null) {
            $wire['meilisearch'] = $this->meilisearch;
        }

        return $wire;
    }
}
