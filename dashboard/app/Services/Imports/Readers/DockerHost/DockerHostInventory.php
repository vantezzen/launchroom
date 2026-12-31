<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\DockerHost;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVolume;
use App\Data\Protocol\V1\HostInspection\ForeignContainer;
use App\Data\Protocol\V1\HostInspection\ForeignNetLink;
use App\Data\Protocol\V1\HostInspection\ForeignVolume;
use App\Data\Protocol\V1\HostInspectionResult;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Services\Imports\Readers\Portainer\PortainerContainers;
use App\Services\Imports\Readers\Support\ContainerDatabases;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Images\ImageReference;
use App\Support\Imports\ConfigFiles\ProxyLabels;
use App\Support\Imports\SealedValues;
use Carbon\CarbonImmutable;

/**
 * A host inspection as a SourceInventory (D143, docs/25 §2.6): the
 * containers another platform or plain `docker compose` runs on one of
 * the team's servers, read by the `host_inspection` task.
 *
 * Projects: a compose project (or swarm stack) is a project; other
 * containers that share a network the user created are one project named
 * after it, the rest a project each. One-off containers (`docker compose
 * run`) are left out. A database image is a database (its data is copied
 * on the server through the import relay, D142, else from a dump the user
 * uploads); the old platform's proxies, updaters and
 * panels are services the planner leaves out. Variables are the values
 * that differ from the image's defaults, read from the sealed values.
 */
final class DockerHostInventory
{
    /** Docker's own networks; any other network is one the user created. */
    private const array DEFAULT_NETWORKS = ['bridge', 'host', 'none', 'ingress', 'docker_gwbridge'];

    /** Images of an old platform's own containers: its panel, agents and helpers. */
    private const array PANEL_IMAGES = [
        'portainer/portainer-ce', 'portainer/portainer-ee', 'portainer/portainer', 'portainer/agent',
        'dokploy/dokploy', 'ghcr.io/coollabsio/coolify', 'coollabsio/coolify', 'ghcr.io/coollabsio/coolify-realtime',
        'ghcr.io/coollabsio/coolify-helper', 'ghcr.io/coollabsio/sentinel', 'caprover/caprover', 'caprover/caprover-edge',
        'easypanel/easypanel',
    ];

    /** Proxies and updaters that work off the Docker socket: launchroom routes and deploys itself. */
    private const array PLATFORM_IMAGES = [
        'traefik' => 'The proxy in front of your containers; launchroom routes domains itself.',
        'nginxproxy/nginx-proxy' => 'The proxy in front of your containers; launchroom routes domains itself.',
        'jwilder/nginx-proxy' => 'The proxy in front of your containers; launchroom routes domains itself.',
        'nginxproxy/acme-companion' => 'Issues certificates for the old proxy; launchroom issues its own.',
        'jc21/nginx-proxy-manager' => 'The proxy in front of your containers; launchroom routes domains itself.',
        'lucaslorentz/caddy-docker-proxy' => 'The proxy in front of your containers; launchroom routes domains itself.',
        'containrrr/watchtower' => 'Updates the old server’s containers; launchroom deploys new versions itself.',
        'nickfedor/watchtower' => 'Updates the old server’s containers; launchroom deploys new versions itself.',
    ];

    /** Exited containers older than this are left out (docs/25 §2.6). */
    private const int STALE_DAYS = 30;

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, ForeignVolume> */
    private array $volumes = [];

    /**
     * @param  array<string, array{env?: array<string, string>, labels?: array<string, string>, cmd?: list<string>, entrypoint?: list<string>}>  $sealed  the opened sealed values by container id
     */
    public function __construct(
        private readonly HostInspectionResult $result,
        private readonly array $sealed,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
    ) {}

    public function build(string $serverName, string $serverRef): SourceInventory
    {
        foreach ($this->result->volumes as $volume) {
            $this->volumes[$volume->name] = $volume;
        }

        $total = count($this->result->containers);
        $done = 0;
        $stale = CarbonImmutable::now()->subDays(self::STALE_DAYS);
        /** @var array<string, array{name: string, services: list<SourceService>, databases: list<SourceDatabase>}> $groups */
        $groups = [];

        foreach ($this->result->containers as $container) {
            $this->progress->report(DiscoveryPhase::Services, ++$done, $total);

            if ($container->compose?->oneoff === true || $this->panel($container)) {
                continue;
            }

            if ($container->state !== 'running' && $container->finishedAt !== null && CarbonImmutable::parse($container->finishedAt)->lessThan($stale)) {
                $this->warnings[] = "{$container->name} stopped more than ".self::STALE_DAYS.' days ago and isn’t imported.';

                continue;
            }

            $item = $this->read($container, $serverRef);
            $networks = $this->userNetworks($container);
            $project = $container->compose?->project;

            [$key, $label] = match (true) {
                $project !== null => ["{$serverRef}:compose:{$project}", $project],
                $networks !== [] => ["{$serverRef}:network:{$networks[0]}", $networks[0]],
                default => ["{$serverRef}:container:{$item->name}", $item->name],
            };

            // A container on several of the user's networks joins the group of the first one that already exists.
            foreach ($networks as $network) {
                if ($project === null && isset($groups["{$serverRef}:network:{$network}"])) {
                    [$key, $label] = ["{$serverRef}:network:{$network}", $network];

                    break;
                }
            }

            $groups[$key] ??= ['name' => $label, 'services' => [], 'databases' => []];

            if ($item instanceof SourceDatabase) {
                $groups[$key]['databases'][] = $item;
            } else {
                $groups[$key]['services'][] = $item;
            }
        }

        if ($this->result->truncated) {
            $this->warnings[] = 'The server runs more than launchroom reads at once, so some containers, variables or labels were left out.';
        }

        if ($this->result->docker->swarm !== 'inactive') {
            $this->warnings[] = 'This server is part of a Docker swarm. launchroom imports what runs here; swarm secrets and configs aren’t readable, so their variables ask for values.';
        }

        $projects = [];

        foreach ($groups as $ref => $group) {
            $projects[] = new SourceProject(ref: $ref, name: $group['name'], environments: [
                new SourceEnvironment(ref: $ref, name: 'production', isProduction: true, services: $group['services'], databases: $group['databases']),
            ]);
        }

        return new SourceInventory(
            source: ImportSourceKind::DockerHost,
            account: $serverName,
            readAt: CarbonImmutable::parse($this->result->inspectedAt)->toIso8601String(),
            projects: $projects,
            warnings: array_values(array_unique($this->warnings)),
        );
    }

    private function read(ForeignContainer $container, string $serverRef): SourceService|SourceDatabase
    {
        $ref = "{$serverRef}:container:{$container->name}";
        $sealed = $this->sealed[$container->id] ?? [];
        $env = $sealed['env'] ?? [];
        $labels = [...($container->labels ?? []), ...($sealed['labels'] ?? [])];
        $hostnames = [$container->name];

        foreach ($container->networks ?? [] as $link) {
            if (! in_array($link->network, self::DEFAULT_NETWORKS, true)) {
                array_push($hostnames, ...($link->aliases ?? []));
            }
        }

        if ($container->compose?->service !== null) {
            $hostnames[] = $container->compose->service;
        }

        $hostnames = array_values(array_unique($hostnames));
        $image = $container->image ?? '';

        if ($container->state !== 'running') {
            $this->warnings[] = "{$container->name} isn’t running on the server; launchroom imports it like the others.";
        }

        $engine = ContainerDatabases::engine($image);

        if ($engine instanceof SourceDatabaseEngine) {
            return ContainerDatabases::database(
                values: $this->values,
                ref: $ref,
                name: $this->name($container),
                image: $image,
                engine: $engine,
                env: $env,
                hostnames: $hostnames,
                // The planner copies it through the server's import relay (D142); the unlock is for servers that don't allow that.
                publicHost: null,
                publicPort: null,
                unlock: DataUnlock::DockerHostDump,
            );
        }

        $repository = $this->repository($image);
        $platform = self::PLATFORM_IMAGES[$repository] ?? null;
        $unsupported = $platform === null ? [] : [new SourceUnsupported(UnsupportedFeature::PlatformService, $platform)];
        $volumes = $this->mounts($container, $unsupported);
        $this->hostConfig($container, $unsupported);
        $proxy = ProxyLabels::read($labels, $env);
        $built = $container->imageDigests === null || $container->imageDigests === [];

        return new SourceService(
            ref: $ref,
            name: $this->name($container),
            kind: $built ? SourceServiceKind::App : SourceServiceKind::Image,
            // An image built on the server can't be pulled anywhere else: the plan asks which repository holds its code.
            git: $built ? new SourceGit(ImportSourceKind::DockerHost->value, $container->name) : null,
            image: $built ? null : new SourceImage($image),
            build: $built ? new SourceBuild(SourceBuilder::Auto) : null,
            start: $this->command($container, $sealed, $unsupported),
            port: $proxy->port ?? $this->exposedPort($container),
            volumes: $volumes,
            domains: PortainerContainers::domains($proxy, $container->name, $unsupported),
            variables: array_map(fn (string $key, string $value): SourceVariable => new SourceVariable($key, $this->values->seal($value)), array_keys($env), array_values($env)),
            hostnames: $hostnames,
            unsupported: $unsupported,
        );
    }

    /**
     * The name in the Compose file (`db`), which is how people know it, not
     * the container's (`wiki-db-1`). Scaled services keep the containers'.
     */
    private function name(ForeignContainer $container): string
    {
        $service = $container->compose?->service;

        if ($service === null || $service === '') {
            return $container->name;
        }

        $same = array_filter($this->result->containers, static fn (ForeignContainer $other): bool => $other->compose?->oneoff !== true
            && $other->compose?->project === $container->compose->project && $other->compose->service === $service);

        return count($same) === 1 ? $service : $container->name;
    }

    /** Is this an old platform's own container (its panel, agent or helper)? */
    private function panel(ForeignContainer $container): bool
    {
        $repository = $this->repository($container->image ?? '');

        if (in_array($repository, self::PANEL_IMAGES, true)) {
            $this->warnings[] = "{$container->name} belongs to the platform that runs this server today and isn’t imported.";

            return true;
        }

        return false;
    }

    /** `traefik:v3` → `traefik`, `ghcr.io/x/y:1` → `ghcr.io/x/y`, Docker Hub's `library/` dropped. */
    private function repository(string $image): string
    {
        $reference = ImageReference::tryParse($image);

        if (! $reference instanceof ImageReference) {
            return strtolower(explode(':', $image, 2)[0]);
        }

        $repository = str_starts_with($reference->repository, 'library/') ? substr($reference->repository, 8) : $reference->repository;

        return in_array($reference->registry, ['docker.io', 'registry-1.docker.io', 'index.docker.io'], true) ? $repository : $reference->registry.'/'.$repository;
    }

    /**
     * @return list<string>
     */
    private function userNetworks(ForeignContainer $container): array
    {
        return array_values(array_filter(
            array_map(static fn (ForeignNetLink $link): string => $link->network, $container->networks ?? []),
            static fn (string $network): bool => ! in_array($network, self::DEFAULT_NETWORKS, true),
        ));
    }

    /**
     * The command when the container runs another one than its image (the
     * sealed values carry it only then). A custom entrypoint is a note:
     * launchroom keeps the image's.
     *
     * @param  array{cmd?: list<string>, entrypoint?: list<string>}  $sealed
     * @param  list<SourceUnsupported>  $unsupported
     */
    private function command(ForeignContainer $container, array $sealed, array &$unsupported): ?string
    {
        if (! $container->customCommand) {
            return null;
        }

        $entrypoint = $sealed['entrypoint'] ?? [];
        $cmd = $sealed['cmd'] ?? [];

        if ($entrypoint !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Runs with its own entrypoint ('.implode(' ', $entrypoint).'); launchroom keeps the image’s.');
        }

        return $cmd === [] ? null : V::command($cmd[0], array_slice($cmd, 1));
    }

    /** The one TCP port the container exposes, when it is one. */
    private function exposedPort(ForeignContainer $container): ?int
    {
        $ports = array_values(array_filter(array_map(static fn (string $port): ?int => preg_match('#^(\d+)/tcp$#', $port, $m) === 1 ? (int) $m[1] : null, $container->exposedPorts ?? [])));

        return count($ports) === 1 ? $ports[0] : null;
    }

    /**
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceVolume>
     */
    private function mounts(ForeignContainer $container, array &$unsupported): array
    {
        $volumes = [];

        foreach ($container->mounts ?? [] as $mount) {
            if ($mount->type === 'volume' && $mount->volume !== null) {
                $size = $this->volumes[$mount->volume]->sizeBytes ?? -1;
                $volumes[] = new SourceVolume($mount->volume, $mount->destination, sizeBytes: $size >= 0 ? $size : null);
            } elseif ($mount->type === 'bind' && str_ends_with((string) $mount->source, 'docker.sock')) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::DockerSocket, 'Mounts the Docker socket; launchroom never gives a container the server’s Docker.');
            } elseif ($mount->type === 'bind' && $mount->source !== null) {
                $volumes[] = new SourceVolume($mount->source, $mount->destination, SourceVolumeKind::Bind);
            }
        }

        return $volumes;
    }

    /**
     * @param  list<SourceUnsupported>  $unsupported
     */
    private function hostConfig(ForeignContainer $container, array &$unsupported): void
    {
        $flags = $container->flags ?? [];

        if (in_array('host_network', $flags, true)) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::HostNetwork, 'Uses the server’s network directly; launchroom gives it its own network and routes its port.');
        }

        if (in_array('privileged', $flags, true)) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Privileged, 'Runs privileged; launchroom never runs a container privileged.');
        }

        if (in_array('devices', $flags, true)) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Devices, 'Uses devices of the server, which launchroom doesn’t pass to containers.');
        }

        if (in_array('cap_add', $flags, true)) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Adds Linux capabilities, which aren’t imported.');
        }

        if (in_array('host_pid', $flags, true) || in_array('host_ipc', $flags, true)) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Shares the server’s processes or memory with it, which launchroom doesn’t do.');
        }

        foreach ($container->ports ?? [] as $port) {
            if ($port->hostPort > 0) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, "Publishes {$port->containerPort}/{$port->protocol} on the server’s port {$port->hostPort}.");
            }
        }
    }
}
