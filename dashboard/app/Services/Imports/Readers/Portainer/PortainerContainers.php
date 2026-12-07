<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Portainer;

use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\ContainerDatabases;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Images\ImageReference;
use App\Support\Imports\ConfigFiles\ProxyLabels;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * One container outside a Portainer stack (docs/25 §2.4), from
 * `docker inspect` through Portainer's Docker proxy: its image, the
 * variables the user set (the image's own defaults are left out, read
 * from the image's inspect), the command when it differs from the
 * image's, mounts, the published port of a database, the proxy labels'
 * domains, and what launchroom doesn't run (host network, privileged,
 * devices, the Docker socket). Portainer itself is skipped; proxies and
 * updaters that run off the Docker socket are the old platform's own.
 */
final class PortainerContainers
{
    /** `SourceGit::$provider` of a container whose image was built on the server: the planner asks for its repository. */
    public const string PROVIDER = ImportSourceKind::Portainer->value;

    /** Docker's own networks; any other network is one the user created. */
    private const array DEFAULT_NETWORKS = ['bridge', 'host', 'none', 'ingress', 'docker_gwbridge'];

    /** Images of the old platform's own containers (Portainer, its agent). */
    private const array PANEL_IMAGES = ['portainer/portainer-ce', 'portainer/portainer-ee', 'portainer/portainer', 'portainer/agent', 'portainer/helper-reset-password'];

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

    /**
     * The user's networks of the container read last (grouping).
     *
     * @var list<string>
     */
    public array $networks = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var array<string, array<array-key, mixed>> image inspects by image id */
    private array $images = [];

    public function __construct(
        private readonly PortainerApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly int $endpoint,
        private readonly string $publicHost,
    ) {}

    /**
     * A container of the list (`/containers/json`) as a service or a
     * database; null for Portainer's own.
     *
     * @param  array<array-key, mixed>  $row
     *
     * @throws SourceReaderFailed
     */
    public function read(array $row): SourceService|SourceDatabase|null
    {
        $this->networks = [];
        $id = V::string($row, 'Id');
        $imageName = V::string($row, 'Image') ?? '';

        if ($id === null || in_array($this->repository($imageName), self::PANEL_IMAGES, true) || V::string(V::object($row, 'Labels'), 'io.portainer.server') !== null) {
            return null;
        }

        $inspect = $this->api->get($this->connection, "/endpoints/{$this->endpoint}/docker/containers/{$id}/json") ?? [];
        $config = V::object($inspect, 'Config');
        $host = V::object($inspect, 'HostConfig');
        $name = ltrim(V::string($inspect, 'Name') ?? $id, '/');
        $image = V::string($config, 'Image') ?? $imageName;
        $imageInspect = $this->image(V::string($inspect, 'Image'));
        $labels = self::labels(V::object($config, 'Labels'));
        $env = $this->env(V::object($config, 'Env'), V::object(V::object($imageInspect, 'Config'), 'Env'));
        $networks = V::object(V::object($inspect, 'NetworkSettings'), 'Networks');
        $this->networks = array_values(array_filter(array_map(strval(...), array_keys($networks)), static fn (string $network): bool => ! in_array($network, self::DEFAULT_NETWORKS, true)));
        $hostnames = [$name];

        foreach ($networks as $network => $settings) {
            if (! in_array((string) $network, self::DEFAULT_NETWORKS, true) && is_array($settings)) {
                array_push($hostnames, ...array_filter(V::object($settings, 'Aliases'), is_string(...)));
            }
        }

        if (($service = V::string($labels, 'com.docker.compose.service')) !== null) {
            $hostnames[] = $service;
        }

        $hostnames = array_values(array_unique($hostnames));

        if (V::string(V::object($inspect, 'State'), 'Status') !== 'running') {
            $this->warnings[] = "{$name} isn’t running in Portainer; launchroom imports it like the others.";
        }

        $engine = ContainerDatabases::engine($image);

        if ($engine instanceof SourceDatabaseEngine) {
            $port = ContainerDatabases::port($engine);
            $binding = $this->binding($host, $port);

            return ContainerDatabases::database(
                values: $this->values,
                ref: "{$this->endpoint}:container:{$name}",
                name: $name,
                image: $image,
                engine: $engine,
                env: $this->envPairs(V::object($config, 'Env')),
                hostnames: $hostnames,
                publicHost: $binding === null || $this->publicHost === '' ? null : $this->publicHost,
                publicPort: $binding,
                unlock: DataUnlock::PortainerPublishPort,
            );
        }

        $platform = self::PLATFORM_IMAGES[$this->repository($image)] ?? null;
        $unsupported = $platform === null ? [] : [new SourceUnsupported(UnsupportedFeature::PlatformService, $platform)];
        $volumes = $this->mounts(V::rows($inspect, 'Mounts'), $unsupported);
        $this->hostConfig($host, $unsupported);
        $proxy = ProxyLabels::read($labels, $env);
        $built = $imageInspect !== [] && V::object($imageInspect, 'RepoDigests') === [];

        return new SourceService(
            ref: "{$this->endpoint}:container:{$name}",
            name: $name,
            kind: $built ? SourceServiceKind::App : SourceServiceKind::Image,
            // An image built on the server can't be pulled anywhere else: the plan asks which repository holds its code.
            git: $built ? new SourceGit(self::PROVIDER, $name) : null,
            image: $built ? null : new SourceImage($image),
            build: $built ? new SourceBuild(SourceBuilder::Auto) : null,
            start: $this->command($config, V::object($imageInspect, 'Config'), $unsupported),
            port: $proxy->port ?? $this->exposedPort($config),
            volumes: $volumes,
            domains: self::domains($proxy, $name, $unsupported),
            variables: array_map(fn (string $key, string $value): SourceVariable => new SourceVariable($key, $this->values->seal($value)), array_keys($env), array_values($env)),
            hostnames: $hostnames,
            unsupported: $unsupported,
        );
    }

    /**
     * Labels or variables as a map: Docker's `{"k": "v"}`, Compose's list
     * form `["k=v"]`, or `["KEY=value"]` from `Config.Env`.
     *
     * @return array<string, string>
     */
    public static function labels(mixed $labels): array
    {
        $map = [];

        foreach (is_array($labels) ? $labels : [] as $key => $value) {
            if (is_int($key) && is_string($value)) {
                [$key, $value] = array_pad(explode('=', $value, 2), 2, '');
            }

            if (is_string($key) && is_scalar($value)) {
                $map[$key] = (string) $value;
            }
        }

        return $map;
    }

    /**
     * The proxy's domains as SourceDomains, and what it does that
     * launchroom doesn't carry over.
     *
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceDomain>
     */
    public static function domains(ProxyLabels $proxy, string $name, array &$unsupported): array
    {
        $domains = [];

        foreach ($proxy->domains as $domain) {
            $domains[] = new SourceDomain(hostname: $domain['host'], generated: V::generated($domain['host']), path: $domain['path']);

            if ($domain['path'] !== null) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::PathRouting, "{$domain['host']} serves {$name} only under {$domain['path']}; launchroom routes whole domains.");
            }
        }

        if ($proxy->basicAuth) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::BasicAuth, "Password protection on {$name} isn’t imported: the proxy keeps only password hashes, so set a new password.");
        }

        if ($proxy->middlewares !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Middleware, 'Proxy middlewares ('.implode(', ', $proxy->middlewares).") on {$name} aren’t imported.");
        }

        foreach ($proxy->unread as $rule) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, "A proxy rule of {$name} names no plain host and isn’t imported: ".mb_strimwidth($rule, 0, 120, '…'));
        }

        return $domains;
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
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    private function image(?string $id): array
    {
        if ($id === null) {
            return [];
        }

        return $this->images[$id] ??= $this->api->get($this->connection, "/endpoints/{$this->endpoint}/docker/images/{$id}/json", optional: true) ?? [];
    }

    /**
     * The variables the user set: the container's, minus those the image
     * sets to the same value (PATH, the engine's version, …).
     *
     * @param  array<array-key, mixed>  $container
     * @param  array<array-key, mixed>  $image
     * @return array<string, string>
     */
    private function env(array $container, array $image): array
    {
        $defaults = $this->envPairs($image);

        return array_filter($this->envPairs($container), static fn (string $value, string $key): bool => ! array_key_exists($key, $defaults) || $defaults[$key] !== $value, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<array-key, mixed>  $env  `["KEY=value"]`
     * @return array<string, string>
     */
    private function envPairs(array $env): array
    {
        $pairs = [];

        foreach ($env as $line) {
            if (is_string($line) && str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $pairs[$key] = $value;
            }
        }

        return $pairs;
    }

    /**
     * The host port a container port is published on for everyone (a
     * binding to 127.0.0.1 only isn't reachable from outside).
     *
     * @param  array<array-key, mixed>  $host
     */
    private function binding(array $host, int $port): ?int
    {
        foreach (V::rows(V::object($host, 'PortBindings'), "{$port}/tcp") as $binding) {
            $ip = V::string($binding, 'HostIp') ?? '';

            if (! in_array($ip, ['127.0.0.1', '::1', 'localhost'], true) && ($published = V::int($binding, 'HostPort')) !== null) {
                return $published;
            }
        }

        return null;
    }

    /**
     * The command (Docker's `Cmd`, which runs after the image's
     * entrypoint) when the container runs another one than its image. A
     * custom entrypoint is a note: launchroom keeps the image's.
     *
     * @param  array<array-key, mixed>  $config
     * @param  array<array-key, mixed>  $image
     * @param  list<SourceUnsupported>  $unsupported
     */
    private function command(array $config, array $image, array &$unsupported): ?string
    {
        $entrypoint = array_values(array_filter(V::object($config, 'Entrypoint'), is_string(...)));
        $cmd = array_values(array_filter(V::object($config, 'Cmd'), is_string(...)));

        if ($image !== [] && $entrypoint !== array_values(array_filter(V::object($image, 'Entrypoint'), is_string(...)))) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Runs with its own entrypoint ('.implode(' ', $entrypoint).'); launchroom keeps the image’s.');
        }

        return $cmd !== [] && ($image === [] || $cmd !== array_values(array_filter(V::object($image, 'Cmd'), is_string(...)))) ? V::command($cmd[0], array_slice($cmd, 1)) : null;
    }

    /**
     * The one TCP port the container exposes, when it is one.
     *
     * @param  array<array-key, mixed>  $config
     */
    private function exposedPort(array $config): ?int
    {
        $ports = array_values(array_filter(array_map(static fn (int|string $port): ?int => preg_match('#^(\d+)/tcp$#', (string) $port, $m) === 1 ? (int) $m[1] : null, array_keys(V::object($config, 'ExposedPorts')))));

        return count($ports) === 1 ? $ports[0] : null;
    }

    /**
     * @param  list<array<array-key, mixed>>  $mounts
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceVolume>
     */
    private function mounts(array $mounts, array &$unsupported): array
    {
        $volumes = [];

        foreach ($mounts as $mount) {
            $destination = V::string($mount, 'Destination');
            $source = V::string($mount, 'Source') ?? '';

            if ($destination === null) {
                continue;
            }

            $type = V::string($mount, 'Type');

            if ($type === 'volume') {
                $volumes[] = new SourceVolume(V::string($mount, 'Name') ?? basename($destination), $destination);
            } elseif ($type === 'bind' && str_ends_with($source, 'docker.sock')) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::DockerSocket, 'Mounts the Docker socket; launchroom never gives a container the server’s Docker.');
            } elseif ($type === 'bind') {
                $volumes[] = new SourceVolume($source, $destination, SourceVolumeKind::Bind);
            }
        }

        return $volumes;
    }

    /**
     * @param  array<array-key, mixed>  $host
     * @param  list<SourceUnsupported>  $unsupported
     */
    private function hostConfig(array $host, array &$unsupported): void
    {
        if (V::string($host, 'NetworkMode') === 'host') {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::HostNetwork, 'Uses the server’s network directly; launchroom gives it its own network and routes its port.');
        }

        if (V::bool($host, 'Privileged')) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Privileged, 'Runs privileged; launchroom never runs a container privileged.');
        }

        if (V::rows($host, 'Devices') !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Devices, 'Uses devices of the server, which launchroom doesn’t pass to containers.');
        }

        if (array_filter(V::object($host, 'CapAdd'), is_string(...)) !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Adds Linux capabilities ('.implode(', ', array_filter(V::object($host, 'CapAdd'), is_string(...))).'), which aren’t imported.');
        }

        foreach (V::object($host, 'PortBindings') as $port => $bindings) {
            foreach (is_array($bindings) ? array_filter($bindings, is_array(...)) : [] as $binding) {
                if (($published = V::string($binding, 'HostPort')) !== null) {
                    $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, "Publishes {$port} on the server’s port {$published}.");
                }
            }
        }
    }
}
