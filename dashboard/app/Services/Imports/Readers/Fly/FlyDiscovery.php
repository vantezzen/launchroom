<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Fly;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * One reading of a Fly.io organization (docs/25 §2.4). Every finished app
 * lands in `$state` as its SourceProject (refs only), so a rate limit
 * pauses the reading and the resume starts at the first unread app.
 *
 * - `GET /v1/apps?org_slug=` lists the apps, `GET /v1/postgres?org_slug=`
 *   and `GET /v1/postgres/{id}` the Managed Postgres clusters.
 * - Per app: `machines`, `volumes`, `secrets` (names only) and
 *   `certificates`. An app whose Machines run Fly Postgres
 *   (`flyio/postgres*`) is a database; only its volumes are read.
 */
final class FlyDiscovery
{
    /** More apps than this in one organization are cut with a warning. */
    public const int MAX_APPS = 500;

    /** Hosts in a value that mean "still at Fly.io". */
    public const array SOURCE_HOSTS = ['.fly.dev', '.internal', '.flycast'];

    /** Keys flyctl adds to a Machine's environment by itself. */
    private const array PLATFORM_KEYS = ['PRIMARY_REGION', 'FLY_PROCESS_GROUP'];

    /** The variable `fly mpg attach` sets on an attached app. */
    private const string ATTACH_KEY = 'DATABASE_URL';

    /**
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        private readonly FlyApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
        private readonly string $organization,
        public array $state = [],
    ) {}

    /**
     * @throws SourceReaderFailed
     */
    public function run(): void
    {
        if (! is_array($this->state['apps'] ?? null)) {
            $answer = $this->get('/v1/apps', ['org_slug' => $this->organization]);

            if ($answer === null) {
                throw SourceReaderFailed::missingScopes("This Fly.io token doesn’t reach the organization {$this->organization}.", [FlyApi::organization()]);
            }

            $apps = [];

            foreach (V::rows($answer, 'apps') as $app) {
                if (($id = V::string($app, 'id')) !== null && ($name = V::string($app, 'name')) !== null) {
                    $apps[] = ['id' => $id, 'name' => $name];
                }
            }

            if (count($apps) > self::MAX_APPS) {
                $this->warn('The organization has more than '.self::MAX_APPS.' apps; launchroom read the first '.self::MAX_APPS.'.');
                $apps = array_slice($apps, 0, self::MAX_APPS);
            }

            $this->state['apps'] = $apps;
            $this->state['name'] = V::string(V::object(V::rows($answer, 'apps')[0] ?? [], 'organization'), 'name') ?? $this->organization;
            $this->report(DiscoveryPhase::Projects);
        }

        if (! is_array($this->state['clusters'] ?? null)) {
            $listed = $this->api->optional($this->connection, '/v1/postgres', ['org_slug' => $this->organization]);
            $this->count();

            if ($listed === null) {
                $this->warn('launchroom couldn’t list the organization’s Managed Postgres clusters with this token.');
            }

            $this->state['clusters'] = array_values(array_filter(array_map(static fn (array $row): ?string => V::string($row, 'id'), V::rows($listed ?? [], 'data')), is_string(...)));
            $this->state['cluster'] = [];
        }

        foreach ($this->stringList($this->state['clusters']) as $id) {
            if (! array_key_exists($id, $this->bucket('cluster'))) {
                $detail = $this->get('/v1/postgres/'.rawurlencode($id));
                $this->put('cluster', $id, is_array($detail['data'] ?? null) ? $detail['data'] : null);
                $this->report(DiscoveryPhase::Databases);
            }
        }

        foreach ($this->apps() as $app) {
            if (! array_key_exists($app['name'], $this->bucket('read'))) {
                $this->put('read', $app['name'], $this->app($app['id'], $app['name'])->toArray());
                $this->report(DiscoveryPhase::Services);
            }
        }
    }

    public function inventory(): SourceInventory
    {
        $projects = [];
        $hosts = self::SOURCE_HOSTS;

        foreach ($this->bucket('cluster') as $cluster) {
            if (is_array($cluster) && ($project = $this->cluster($cluster)) instanceof SourceProject) {
                $projects[] = $project;
                array_push($hosts, ...array_map(static fn (string $host): string => explode(':', $host, 2)[0], $project->environments[0]->databases[0]->hostnames ?? []));
            }
        }

        foreach ($this->apps() as $app) {
            $project = $this->bucket('read')[$app['name']] ?? null;

            if (is_array($project)) {
                $projects[] = SourceProject::from($project);
            }
        }

        return new SourceInventory(
            source: ImportSourceKind::Fly,
            account: is_string($this->state['name'] ?? null) ? $this->state['name'] : $this->organization,
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $projects,
            sourceHosts: array_values(array_unique($hosts)),
            warnings: array_values(array_unique(array_filter($this->bucket('warnings'), is_string(...)))),
        );
    }

    public function done(): int
    {
        return is_int($this->state['requests'] ?? null) ? $this->state['requests'] : 0;
    }

    public function total(): ?int
    {
        if (! is_array($this->state['apps'] ?? null) || ! is_array($this->state['clusters'] ?? null)) {
            return null;
        }

        // Four reads an app, one per cluster, plus the two lists.
        return max($this->done(), count($this->apps()) * 4 + count($this->state['clusters']) + 2);
    }

    /**
     * @throws SourceReaderFailed
     */
    private function app(string $id, string $name): SourceProject
    {
        $machines = array_values(array_filter($this->list($this->get("/v1/apps/{$name}/machines")), static fn (array $machine): bool => ! in_array(V::string($machine, 'state'), ['destroyed', 'destroying', 'replacing'], true)));
        $volumes = [];

        foreach ($this->list($this->get("/v1/apps/{$name}/volumes")) as $volume) {
            if (($volumeId = V::string($volume, 'id')) !== null) {
                $volumes[$volumeId] = $volume;
            }
        }

        $environment = new SourceEnvironment(ref: $id.':production', name: 'production', isProduction: true);

        if (array_any($machines, $this->postgres(...))) {
            $environment->databases[] = $this->flyPostgres($id, $name, $machines, $volumes);

            return new SourceProject(ref: $id, name: $name, environments: [$environment]);
        }

        $secrets = $this->api->optional($this->connection, "/v1/apps/{$name}/secrets");
        $this->count();

        if ($secrets === null) {
            $this->warn("launchroom couldn’t list the secrets of {$name}; add them in launchroom after the import.");
        }

        $certificates = $this->api->optional($this->connection, "/v1/apps/{$name}/certificates");
        $this->count();
        $secretKeys = array_values(array_filter(array_map(static fn (array $row): ?string => V::string($row, 'name'), V::rows($secrets ?? [], 'secrets')), is_string(...)));

        // Scheduled Machines run on their own; the others by process group.
        $groups = [];
        $scheduled = [];

        foreach ($machines as $machine) {
            $config = V::object($machine, 'config');

            if (V::string($config, 'schedule') !== null) {
                $scheduled[] = $machine;
            } else {
                $groups[V::string(V::object($config, 'metadata'), 'fly_process_group') ?? 'app'][] = $machine;
            }
        }

        $web = array_find_key($groups, static fn (array $group): bool => self::httpPort($group[0]) !== null) ?? (isset($groups['app']) ? 'app' : array_key_first($groups));

        foreach ($groups as $group => $members) {
            $primary = $group === $web;
            $service = $this->service($id, $name, $group, $members, $volumes, $secretKeys, $primary);

            if ($primary) {
                $service->domains = $this->domains($name, V::rows($certificates ?? [], 'certificates'), $service);
            }

            $environment->services[] = $service;
        }

        foreach ($scheduled as $machine) {
            $environment->services[] = $this->scheduled($id, $name, $machine, $volumes, $secretKeys);
        }

        return new SourceProject(ref: $id, name: $name, environments: [$environment]);
    }

    /**
     * One process group as a service: the group the app's HTTP service
     * serves is the app (named like it), the others its workers.
     *
     * @param  list<array<array-key, mixed>>  $machines
     * @param  array<string, array<array-key, mixed>>  $volumes
     * @param  list<string>  $secretKeys
     */
    private function service(string $appId, string $app, string $group, array $machines, array $volumes, array $secretKeys, bool $primary): SourceService
    {
        $machine = $machines[0];
        $config = V::object($machine, 'config');
        [$git, $image] = $this->source($app, $machine);
        $port = self::httpPort($machine);
        $unsupported = [];
        $regions = array_values(array_unique(array_filter(array_map(static fn (array $row): ?string => V::string($row, 'region'), $machines), is_string(...))));

        if (count($regions) > 1) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Runs in '.implode(', ', $regions).' at Fly.io; launchroom runs its replicas on the servers you pick.');
        }

        return new SourceService(
            ref: "{$appId}/{$group}",
            name: $primary ? $app : "{$app}-{$group}",
            kind: match (true) {
                $image instanceof SourceImage => SourceServiceKind::Image,
                $primary => SourceServiceKind::App,
                default => SourceServiceKind::Worker,
            },
            git: $git,
            image: $image,
            start: $this->command($config),
            port: $port ?? ($primary ? $this->internalPort($machine) : null),
            healthPath: $this->healthPath($config),
            replicas: count($machines),
            volumes: $this->mounts($config, $volumes),
            variables: $this->variables($app, $config, $secretKeys),
            hostnames: $primary ? ["{$app}.internal", "{$app}.flycast"] : ["{$group}.process.{$app}.internal"],
            unsupported: $unsupported,
        );
    }

    /**
     * A Machine created with a schedule (`hourly`, `daily`, `weekly`,
     * `monthly`): Fly starts it about once per period; launchroom runs it
     * as a cron at the start of the period.
     *
     * @param  array<array-key, mixed>  $machine
     * @param  array<string, array<array-key, mixed>>  $volumes
     * @param  list<string>  $secretKeys
     */
    private function scheduled(string $appId, string $app, array $machine, array $volumes, array $secretKeys): SourceService
    {
        $config = V::object($machine, 'config');
        [$git, $image] = $this->source($app, $machine);
        $schedule = (string) V::string($config, 'schedule');
        $name = V::string($machine, 'name') ?? (string) V::string($machine, 'id');

        return new SourceService(
            ref: "{$appId}/machine:".(V::string($machine, 'id') ?? $name),
            name: $name,
            kind: $image instanceof SourceImage ? SourceServiceKind::Image : SourceServiceKind::Cron,
            git: $git,
            image: $image,
            start: $this->command($config),
            schedule: $schedule,
            volumes: $this->mounts($config, $volumes),
            variables: $this->variables($app, $config, $secretKeys),
            unsupported: [new SourceUnsupported(UnsupportedFeature::Other, "Fly.io starts this Machine about once per period ({$schedule}) at no fixed time; launchroom runs it at the start of each period.")],
        );
    }

    /**
     * Where the code comes from: an image Fly built (`registry.fly.io/<app>`)
     * needs its repository, picked in launchroom; any other image is
     * pulled as it is.
     *
     * @param  array<array-key, mixed>  $machine
     * @return array{?SourceGit, ?SourceImage}
     */
    private function source(string $app, array $machine): array
    {
        $config = V::object($machine, 'config');
        $reference = V::string($config, 'image') ?? '';
        $registry = V::string(V::object($machine, 'image_ref'), 'registry') ?? strtolower(explode('/', $reference, 2)[0]);

        if ($registry === 'registry.fly.io' || str_starts_with($reference, 'registry.fly.io/')) {
            return [new SourceGit(FlyReader::PROVIDER, $app), null];
        }

        // Docker Hub's own address as Fly writes it (`registry-1.docker.io/library/ubuntu:latest`) as people write it.
        $reference = (string) preg_replace('#^(?:registry-1\.)?docker\.io/(?:library/)?#', '', $reference);

        return [null, $reference === '' ? null : new SourceImage($reference)];
    }

    /**
     * `[env]` values the Machine carries (flyctl's own keys dropped), then
     * every secret by name: Fly never hands secret values out, except
     * `DATABASE_URL` of an app attached to a Managed Postgres cluster,
     * which becomes a reference to that cluster.
     *
     * @param  array<array-key, mixed>  $config
     * @param  list<string>  $secretKeys
     * @return list<SourceVariable>
     */
    private function variables(string $app, array $config, array $secretKeys): array
    {
        $variables = [];
        $keys = [];

        foreach (V::object($config, 'env') as $key => $value) {
            $key = (string) $key;

            if (in_array($key, self::PLATFORM_KEYS, true) || str_starts_with($key, 'FLY_') || ! is_scalar($value)) {
                continue;
            }

            $keys[] = $key;
            $variables[] = new SourceVariable(key: $key, value: $this->values->seal((string) $value));
        }

        $cluster = $this->attachedCluster($app);

        foreach ($secretKeys as $key) {
            if (in_array($key, $keys, true)) {
                continue;
            }

            if ($key === self::ATTACH_KEY && $cluster !== null) {
                $placeholder = '${{'.$cluster.'.'.$key.'}}';
                $variables[] = new SourceVariable(
                    key: $key,
                    secret: true,
                    template: $this->values->seal($placeholder),
                    references: [new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Url, key: $key, target: $cluster)],
                );

                continue;
            }

            $variables[] = new SourceVariable(key: $key, readable: false, secret: true);
        }

        return $variables;
    }

    /**
     * Volumes the Machine mounts, by name, with their size.
     *
     * @param  array<array-key, mixed>  $config
     * @param  array<string, array<array-key, mixed>>  $volumes
     * @return list<SourceVolume>
     */
    private function mounts(array $config, array $volumes): array
    {
        $mounts = [];

        foreach (V::rows($config, 'mounts') as $mount) {
            $path = V::string($mount, 'path');
            $volume = $volumes[V::string($mount, 'volume') ?? ''] ?? [];
            $name = V::string($volume, 'name') ?? V::string($mount, 'name');

            if ($path === null || $name === null) {
                continue;
            }

            $size = V::int($volume, 'size_gb') ?? V::int($mount, 'size_gb');
            $mounts[] = new SourceVolume($name, $path, sizeBytes: $size === null ? null : $size * 1024 ** 3);
        }

        return $mounts;
    }

    /**
     * The app's certificates as its custom domains, with its `<app>.fly.dev`
     * address as the generated one. Wildcard and uploaded certificates are
     * noted on the service.
     *
     * @param  list<array<array-key, mixed>>  $certificates
     * @return list<SourceDomain>
     */
    private function domains(string $app, array $certificates, SourceService $service): array
    {
        $domains = [new SourceDomain("{$app}.fly.dev", generated: true)];

        foreach ($certificates as $certificate) {
            $hostname = strtolower((string) V::string($certificate, 'hostname'));

            if ($hostname === '') {
                continue;
            }

            if (str_starts_with($hostname, '*.')) {
                $service->unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, "The wildcard certificate {$hostname} isn’t imported; add each name launchroom should serve as its own domain.");

                continue;
            }

            if (V::bool($certificate, 'has_custom_certificate')) {
                $service->unsupported[] = new SourceUnsupported(UnsupportedFeature::CustomCertificate, "{$hostname} uses an uploaded certificate at Fly.io; launchroom issues one with Let’s Encrypt.");
            }

            $domains[] = new SourceDomain($hostname, generated: str_ends_with($hostname, '.fly.dev'));
        }

        return $domains;
    }

    /**
     * A Fly Postgres app (an ordinary app running `flyio/postgres-flex`):
     * reached on the organization's private network only.
     *
     * @param  list<array<array-key, mixed>>  $machines
     * @param  array<string, array<array-key, mixed>>  $volumes
     */
    private function flyPostgres(string $id, string $name, array $machines, array $volumes): SourceDatabase
    {
        $machine = array_find($machines, $this->postgres(...)) ?? $machines[0];
        $image = (string) preg_replace('#^(?:registry-1\.)?docker\.io/#', '', (string) V::string(V::object($machine, 'config'), 'image'));
        $size = array_find(array_map(static fn (array $volume): ?int => V::int($volume, 'size_gb'), $volumes), static fn (?int $size): bool => $size !== null);

        return new SourceDatabase(
            ref: $id,
            name: $name,
            engine: SourceDatabaseEngine::Postgres,
            version: V::version($image),
            image: $image === '' ? null : $image,
            hostnames: ["{$name}.internal", "{$name}.flycast", "top2.nearest.of.{$name}.internal", "primary.{$name}.internal"],
            access: new DataAccess(unlock: DataUnlock::FlyProxy),
            sizeBytes: $size === null ? null : $size * 1024 ** 3,
            unsupported: count($machines) > 1 ? [new SourceUnsupported(UnsupportedFeature::Other, 'Runs '.count($machines).' Machines with replication at Fly.io; launchroom runs one Postgres server.')] : [],
        );
    }

    /**
     * A Managed Postgres cluster as a project of its own (the apps attached
     * to it join it through their references).
     *
     * @param  array<array-key, mixed>  $cluster
     */
    private function cluster(array $cluster): ?SourceProject
    {
        $id = V::string($cluster, 'id');

        if ($id === null || in_array(V::string($cluster, 'status'), ['deleting', 'deleted', 'failed'], true)) {
            return null;
        }

        $name = V::string($cluster, 'name') ?? $id;
        $hostnames = [];

        foreach (['direct', 'pooler'] as $endpoint) {
            $row = V::object(V::object(V::object($cluster, 'endpoints'), 'primary'), $endpoint);

            if (($host = V::string($row, 'host')) !== null) {
                $hostnames[] = strtolower($host);
                $hostnames[] = strtolower($host).':'.(V::int($row, 'port') ?? 5432);
            }
        }

        return new SourceProject(ref: $id, name: $name, environments: [new SourceEnvironment(
            ref: $id.':production',
            name: 'production',
            isProduction: true,
            databases: [new SourceDatabase(
                ref: $id,
                name: $name,
                engine: SourceDatabaseEngine::Postgres,
                version: V::string($cluster, 'pg_major_version'),
                flavour: V::bool($cluster, 'postgis_enabled') ? 'postgis' : null,
                hostnames: array_values(array_unique($hostnames)),
                access: new DataAccess(unlock: DataUnlock::FlyProxy),
                sizeBytes: V::int($cluster, 'storage_used_bytes'),
                unsupported: (V::int($cluster, 'replicas') ?? 0) > 0 ? [new SourceUnsupported(UnsupportedFeature::Other, 'Has '.V::int($cluster, 'replicas').' replicas at Fly.io; launchroom runs one Postgres server.')] : [],
            )],
        )]);
    }

    /** The cluster `$app` is attached to (Fly lists the attached apps per cluster). */
    private function attachedCluster(string $app): ?string
    {
        foreach ($this->bucket('cluster') as $id => $cluster) {
            if (is_array($cluster) && array_any(V::rows($cluster, 'attached_apps'), static fn (array $row): bool => V::string($row, 'name') === $app)) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $machine
     */
    private function postgres(array $machine): bool
    {
        $repository = V::string(V::object($machine, 'image_ref'), 'repository') ?? explode(':', (string) V::string(V::object($machine, 'config'), 'image'), 2)[0];

        return preg_match('#(^|/)flyio/postgres(-flex)?$#', strtolower($repository)) === 1;
    }

    /**
     * The command a Machine runs: `init.exec`, else entrypoint and cmd.
     *
     * @param  array<array-key, mixed>  $config
     */
    private function command(array $config): ?string
    {
        $init = V::object($config, 'init');
        $exec = V::object($init, 'exec');

        return V::command(null, $exec !== [] ? $exec : [...V::object($init, 'entrypoint'), ...V::object($init, 'cmd')]);
    }

    /**
     * The internal port of the Machine's first service with an HTTP handler.
     *
     * @param  array<array-key, mixed>  $machine
     */
    private static function httpPort(array $machine): ?int
    {
        foreach (V::rows(V::object($machine, 'config'), 'services') as $service) {
            foreach (V::rows($service, 'ports') as $port) {
                if (in_array('http', V::object($port, 'handlers'), true)) {
                    return V::int($service, 'internal_port');
                }
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $machine
     */
    private function internalPort(array $machine): ?int
    {
        return V::int(V::rows(V::object($machine, 'config'), 'services')[0] ?? [], 'internal_port');
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    private function healthPath(array $config): ?string
    {
        foreach (V::object($config, 'checks') as $check) {
            if (is_array($check) && V::string($check, 'type') === 'http' && ($path = V::string($check, 'path')) !== null && str_starts_with($path, '/')) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    private function get(string $path, array $query = []): ?array
    {
        $answer = $this->api->get($this->connection, $path, $query);
        $this->count();

        return $answer;
    }

    /**
     * @param  array<array-key, mixed>|null  $answer
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function list(?array $answer): array
    {
        if ($answer !== null && ! array_is_list($answer)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Fly.io’s API answered in a shape launchroom doesn’t know.');
        }

        return array_values(array_filter($answer ?? [], is_array(...)));
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function apps(): array
    {
        $apps = [];

        foreach (is_array($this->state['apps'] ?? null) ? $this->state['apps'] : [] as $app) {
            if (is_array($app) && is_string($app['id'] ?? null) && is_string($app['name'] ?? null)) {
                $apps[] = ['id' => $app['id'], 'name' => $app['name']];
            }
        }

        return $apps;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    private function count(): void
    {
        $this->state['requests'] = $this->done() + 1;
    }

    private function warn(string $warning): void
    {
        $warnings = $this->bucket('warnings');
        $warnings[] = $warning;
        $this->state['warnings'] = $warnings;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function bucket(string $name): array
    {
        $bucket = $this->state[$name] ?? [];

        return is_array($bucket) ? $bucket : [];
    }

    private function put(string $name, string $key, mixed $value): void
    {
        $bucket = $this->bucket($name);
        $bucket[$key] = $value;
        $this->state[$name] = $bucket;
    }

    private function report(DiscoveryPhase $phase): void
    {
        $this->progress->report($phase, $this->done(), $this->total());
    }
}
