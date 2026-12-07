<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\CapRover;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\SourceBuild;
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
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\ContainerDatabases;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Reads a CapRover instance (docs/25 §2.4, research 03 §3): its projects
 * (CapRover 1.14+) and `appDefinitions`, which carry every app's
 * variables, volumes, port mappings, domains, instance count, repository
 * and deployed versions in clear text. One-click databases are ordinary
 * apps: an app running a database image becomes a database, its logins
 * from the image's variables, copied through a port mapped on the server
 * (URL import) or, without one, after the user maps one.
 *
 * Apps are reached by their name, or by `srv-captain--<name>` (the
 * service name before 1.15, which still resolves); both go into the
 * hostnames. Two requests for the whole instance.
 */
final class CapRoverDiscovery
{
    /** The service name prefix CapRover used before 1.15 (`getServiceName`), still an alias. */
    public const string LEGACY_PREFIX = 'srv-captain--';

    /** Images CapRover deploys before an app's first deploy. */
    private const string PLACEHOLDER = 'caprover/caprover-placeholder-app';

    /** @var list<string> */
    private array $warnings = [];

    private int $done = 0;

    public function __construct(
        private readonly CapRoverApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
    ) {}

    /**
     * @throws SourceReaderFailed
     */
    public function run(string $account): SourceInventory
    {
        $this->progress->report(DiscoveryPhase::Projects, 0);
        $projects = V::rows($this->api->get($this->connection, '/user/projects', optional: true) ?? [], 'projects');
        $definitions = $this->api->get($this->connection, '/user/apps/appDefinitions') ?? [];
        $apps = V::rows($definitions, 'appDefinitions');
        $rootDomain = V::string($definitions, 'rootDomain');
        $panelHost = V::host($this->connection->baseUrl) ?? '';
        $total = count($apps);

        $names = [];

        foreach ($projects as $project) {
            if (($id = V::string($project, 'id')) !== null) {
                $names[$id] = $project;
            }
        }

        /** @var array<string, array{name: string, services: list<SourceService>, databases: list<SourceDatabase>}> $grouped */
        $grouped = [];

        foreach ($apps as $app) {
            $name = V::string($app, 'appName');

            if ($name === null) {
                continue;
            }

            $projectId = V::string($app, 'projectId');
            [$ref, $label] = $projectId !== null && isset($names[$projectId])
                ? [$projectId, $this->projectName($names, $projectId)]
                // An app outside a project (or before CapRover had projects) is a project of its own; links join it with what it uses.
                : ['app:'.$name, $name];
            $grouped[$ref] ??= ['name' => $label, 'services' => [], 'databases' => []];
            $item = $this->app($app, $name, $rootDomain, $panelHost);

            if ($item instanceof SourceDatabase) {
                $grouped[$ref]['databases'][] = $item;
            } else {
                $grouped[$ref]['services'][] = $item;
            }

            $this->progress->report($item instanceof SourceDatabase ? DiscoveryPhase::Databases : DiscoveryPhase::Services, ++$this->done, $total);
        }

        $sourceProjects = [];

        foreach ($grouped as $ref => $group) {
            $sourceProjects[] = new SourceProject(ref: $ref, name: $group['name'], environments: [new SourceEnvironment(
                ref: $ref,
                name: 'production',
                isProduction: true,
                services: $group['services'],
                databases: $group['databases'],
            )]);
        }

        return new SourceInventory(
            source: ImportSourceKind::CapRover,
            account: $account,
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $sourceProjects,
            sourceHosts: array_values(array_unique(array_filter([$panelHost, $rootDomain === null ? '' : '.'.$rootDomain], static fn (string $host): bool => $host !== ''))),
            warnings: array_values(array_unique($this->warnings)),
        );
    }

    /**
     * A nested project's name with its parents (`clients / acme`).
     *
     * @param  array<string, array<array-key, mixed>>  $projects
     */
    private function projectName(array $projects, string $id): string
    {
        $parts = [];
        $seen = [];

        while ($id !== '' && isset($projects[$id]) && ! isset($seen[$id])) {
            $seen[$id] = true;
            array_unshift($parts, V::string($projects[$id], 'name') ?? $id);
            $id = V::string($projects[$id], 'parentProjectId') ?? '';
        }

        return implode(' / ', $parts);
    }

    /**
     * @param  array<array-key, mixed>  $app
     */
    private function app(array $app, string $name, ?string $rootDomain, string $panelHost): SourceService|SourceDatabase
    {
        $env = [];

        foreach (V::rows($app, 'envVars') as $row) {
            $key = V::string($row, 'key');

            if ($key !== null) {
                $env[$key] = is_scalar($row['value'] ?? null) ? (string) $row['value'] : '';
            }
        }

        $image = $this->deployedImage($app);
        $repoInfo = V::object(V::object($app, 'appPushWebhook'), 'repoInfo');
        $repository = V::string($repoInfo, 'repo');
        $hostnames = [$name, self::LEGACY_PREFIX.$name];
        $engine = $repository === null && ! $this->builtHere($image) ? ContainerDatabases::engine($image) : null;

        if ($engine instanceof SourceDatabaseEngine && $image !== null) {
            $port = ContainerDatabases::port($engine);
            $mapped = array_find(V::rows($app, 'ports'), static fn (array $row): bool => V::int($row, 'containerPort') === $port);

            return ContainerDatabases::database(
                values: $this->values,
                ref: $name,
                name: $name,
                image: $image,
                engine: $engine,
                env: $env,
                hostnames: $hostnames,
                publicHost: $mapped === null || $panelHost === '' ? null : $panelHost,
                publicPort: $mapped === null ? null : V::int($mapped, 'hostPort'),
                unlock: DataUnlock::CapRoverPortMapping,
                unsupported: (int) V::int($app, 'instanceCount') > 1 ? [new SourceUnsupported(UnsupportedFeature::Other, 'Runs several instances in CapRover; launchroom runs one database server.')] : [],
            );
        }

        $unsupported = $this->unsupported($app);
        $web = ! V::bool($app, 'notExposeAsWebApp');
        [$git, $sourceImage] = $this->source($app, $name, $repository, $image, $unsupported);

        return new SourceService(
            ref: $name,
            name: $name,
            kind: match (true) {
                $sourceImage instanceof SourceImage => SourceServiceKind::Image,
                $web => SourceServiceKind::App,
                default => SourceServiceKind::Worker,
            },
            git: $git,
            image: $sourceImage,
            // CapRover builds the Dockerfile its captain-definition names; the file is read from the repository when launchroom reaches it.
            build: $git instanceof SourceGit ? new SourceBuild(SourceBuilder::Auto) : null,
            port: $web ? (V::int($app, 'containerHttpPort') ?? 80) : null,
            replicas: V::int($app, 'instanceCount'),
            volumes: $this->volumes($app),
            domains: $web ? $this->domains($app, $name, $rootDomain) : [],
            variables: array_map(fn (string $key, string $value): SourceVariable => new SourceVariable($key, $this->values->seal($value)), array_keys($env), array_values($env)),
            hostnames: $hostnames,
            unsupported: $unsupported,
        );
    }

    /**
     * Where the app's code comes from: the push webhook's repository, an
     * image deployed by name, or (uploads, the CLI, a never-deployed app)
     * nothing CapRover names, so the plan asks for the repository.
     *
     * @param  array<array-key, mixed>  $app
     * @param  list<SourceUnsupported>  $unsupported
     * @return array{?SourceGit, ?SourceImage}
     */
    private function source(array $app, string $name, ?string $repository, ?string $image, array &$unsupported): array
    {
        $relative = trim(V::string($app, 'captainDefinitionRelativeFilePath') ?? './captain-definition');
        $folder = dirname(preg_replace('#^\./#', '', $relative) ?? $relative);
        $directory = $folder === '.' ? '' : trim($folder, '/');

        if (basename($relative) !== CapRoverReader::DEFINITION) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Its captain-definition is named '.basename($relative).'; launchroom reads files named captain-definition, so it detects how to build.');
        }

        if ($repository !== null) {
            $branch = V::string(V::object(V::object($app, 'appPushWebhook'), 'repoInfo'), 'branch');

            return [V::git($repository, $branch, $directory), null];
        }

        if ($image !== null && ! $this->builtHere($image) && ! str_starts_with($image, self::PLACEHOLDER)) {
            return [null, new SourceImage($image)];
        }

        if ($image === null || str_starts_with($image, self::PLACEHOLDER)) {
            $this->warnings[] = "{$name} was never deployed in CapRover, so launchroom asks which repository holds its code.";
        }

        return [new SourceGit(CapRoverReader::PROVIDER, $name, null, $directory), null];
    }

    /**
     * The image of the deployed version (`versions[].deployedImageName`).
     *
     * @param  array<array-key, mixed>  $app
     */
    private function deployedImage(array $app): ?string
    {
        $versions = V::rows($app, 'versions');
        $deployed = V::int($app, 'deployedVersion');
        $current = array_find($versions, static fn (array $version): bool => V::int($version, 'version') === $deployed && V::string($version, 'deployedImageName') !== null);

        if ($current !== null) {
            return V::string($current, 'deployedImageName');
        }

        $named = array_values(array_filter($versions, static fn (array $version): bool => V::string($version, 'deployedImageName') !== null));

        return $named === [] ? null : V::string($named[count($named) - 1], 'deployedImageName');
    }

    /** CapRover built the image from an upload or a repository (`img-captain-<app>`, pushed to its own registry). */
    private function builtHere(?string $image): bool
    {
        return $image !== null && str_contains($image, 'img-captain-');
    }

    /**
     * @param  array<array-key, mixed>  $app
     * @return list<SourceVolume>
     */
    private function volumes(array $app): array
    {
        $volumes = [];

        foreach (V::rows($app, 'volumes') as $row) {
            $path = V::string($row, 'containerPath');

            if ($path === null) {
                continue;
            }

            $host = V::string($row, 'hostPath');
            // Volumes created before 1.15 are `captain--<name>` on the server; the name the user gave is the part after it.
            $volume = preg_replace('/^captain--/', '', V::string($row, 'volumeName') ?? basename($path)) ?? basename($path);

            $volumes[] = $host !== null
                ? new SourceVolume($host, $path, SourceVolumeKind::Bind)
                : new SourceVolume($volume, $path);
        }

        return $volumes;
    }

    /**
     * The custom domains, and the app's `<name>.<root domain>` (CapRover's
     * own, dropped). `redirectDomain` sends every other domain to it.
     *
     * @param  array<array-key, mixed>  $app
     * @return list<SourceDomain>
     */
    private function domains(array $app, string $name, ?string $rootDomain): array
    {
        $redirect = V::string($app, 'redirectDomain');
        $redirect = $redirect === null ? null : strtolower($redirect);
        $domains = $rootDomain === null ? [] : [new SourceDomain(hostname: strtolower("{$name}.{$rootDomain}"), generated: true)];

        foreach (V::rows($app, 'customDomain') as $row) {
            $host = V::string($row, 'publicDomain');

            if ($host === null) {
                continue;
            }

            $host = strtolower($host);
            $domains[] = new SourceDomain(
                hostname: $host,
                generated: V::generated($host, $rootDomain),
                redirectTo: $redirect !== null && $redirect !== $host ? $redirect : null,
            );
        }

        return $domains;
    }

    /**
     * What CapRover does for the app that launchroom doesn't carry over.
     *
     * @param  array<array-key, mixed>  $app
     * @return list<SourceUnsupported>
     */
    private function unsupported(array $app): array
    {
        $unsupported = [];

        if (V::string(V::object($app, 'httpAuth'), 'user') !== null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::BasicAuth, 'Password protection (HTTP basic auth) isn’t imported.');
        }

        if (V::string($app, 'customNginxConfig') !== null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Middleware, 'Its custom nginx configuration isn’t imported.');
        }

        if (V::string($app, 'preDeployFunction') !== null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Its pre-deploy script runs only in CapRover and isn’t imported.');
        }

        if (V::string($app, 'serviceUpdateOverride') !== null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Its Docker Swarm service override isn’t imported.');
        }

        foreach (V::rows($app, 'ports') as $port) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Maps container port '.(V::int($port, 'containerPort') ?? '?').' to the server’s port '.(V::int($port, 'hostPort') ?? '?').'.');
        }

        return $unsupported;
    }
}
