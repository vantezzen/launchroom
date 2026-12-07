<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Portainer;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\SourceCompose;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\ProxyLabels;
use App\Support\Imports\ConfigFiles\RepositoryYaml;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Walks a Portainer instance (docs/25 §2.4): `/endpoints` and `/stacks`,
 * then per Docker environment its stacks' files (`/stacks/{id}/file`) and
 * the containers outside them (`/docker/containers/json`, one inspect per
 * container and one per image, PortainerContainers).
 *
 * Projects: a stack is a project (its Compose file goes through the
 * Compose import); containers of a Compose project Portainer didn't
 * deploy are a project per Compose project; standalone containers that
 * share a network the user created are one project named after it, the
 * others a project each (links join an app with its database anyway).
 */
final class PortainerDiscovery
{
    /** Portainer's environment types read as Docker (`portainer.EndpointType`): local socket or TCP, and the agent. */
    private const array DOCKER_TYPES = [1, 2];

    /** Stack types (`portainer.StackType`). */
    private const int SWARM_STACK = 1;

    private const int KUBERNETES_STACK = 3;

    /** Stack files read at most (the Compose import's own limit). */
    private const int MAX_COMPOSE_BYTES = 262144;

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $hosts = [];

    private int $done = 0;

    private int $total = 0;

    public function __construct(
        private readonly PortainerApi $api,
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
        $panelHost = V::host($this->connection->baseUrl) ?? '';
        $endpoints = $this->rows($this->api->get($this->connection, '/endpoints'));
        $stacks = $this->rows($this->api->get($this->connection, '/stacks'));
        $docker = array_values(array_filter($endpoints, function (array $endpoint): bool {
            $type = V::int($endpoint, 'Type');
            $name = V::string($endpoint, 'Name') ?? '';

            if (! in_array($type, self::DOCKER_TYPES, true)) {
                $this->warnings[] = $type === 4
                    ? "The environment {$name} is an Edge agent, which launchroom doesn’t read through Portainer."
                    : "The environment {$name} isn’t a Docker environment, so launchroom doesn’t read it.";

                return false;
            }

            if (V::int($endpoint, 'Status') === 2) {
                $this->warnings[] = "The environment {$name} is down in Portainer, so launchroom couldn’t read it.";

                return false;
            }

            return true;
        }));
        $this->total = count($stacks);
        $projects = [];

        foreach ($docker as $endpoint) {
            $id = V::int($endpoint, 'Id');

            if ($id === null) {
                continue;
            }

            $prefix = count($docker) > 1 ? ' ('.(V::string($endpoint, 'Name') ?? (string) $id).')' : '';
            $publicHost = $this->publicHost($endpoint, $panelHost);
            $mine = array_values(array_filter($stacks, static fn (array $stack): bool => V::int($stack, 'EndpointId') === $id));
            $containers = $this->rows($this->api->get($this->connection, "/endpoints/{$id}/docker/containers/json", ['all' => '1']));
            $this->total += count($containers);

            array_push($projects, ...$this->stacks($id, $mine, $containers, $prefix));
            array_push($projects, ...$this->containers($id, $mine, $containers, $publicHost, $prefix));
        }

        return new SourceInventory(
            source: ImportSourceKind::Portainer,
            account: $account,
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $projects,
            sourceHosts: array_values(array_unique(array_filter([$panelHost, ...$this->hosts], static fn (string $host): bool => $host !== ''))),
            warnings: array_values(array_unique($this->warnings)),
        );
    }

    /**
     * Where the environment's published ports are reached: its public URL
     * (Portainer's setting for exactly this), else the host of its Docker
     * or agent address, else (the local socket) the panel's.
     *
     * @param  array<array-key, mixed>  $endpoint
     */
    private function publicHost(array $endpoint, string $panelHost): string
    {
        $host = V::host(V::string($endpoint, 'PublicURL'))
            ?? (str_starts_with((string) V::string($endpoint, 'URL'), 'unix://') || str_starts_with((string) V::string($endpoint, 'URL'), 'npipe://') ? null : V::host(V::string($endpoint, 'URL')))
            ?? $panelHost;

        if ($host !== '') {
            $this->hosts[] = $host;
        }

        return $host;
    }

    /**
     * @param  list<array<array-key, mixed>>  $stacks
     * @param  list<array<array-key, mixed>>  $containers
     * @return list<SourceProject>
     *
     * @throws SourceReaderFailed
     */
    private function stacks(int $endpoint, array $stacks, array $containers, string $suffix): array
    {
        $projects = [];

        foreach ($stacks as $stack) {
            $id = V::int($stack, 'Id');
            $name = V::string($stack, 'Name');

            if ($id === null || $name === null) {
                continue;
            }

            if (V::int($stack, 'Type') === self::KUBERNETES_STACK) {
                $this->warnings[] = "The stack {$name} runs on Kubernetes, which launchroom doesn’t import.";

                continue;
            }

            $ref = "{$endpoint}:stack:{$id}";
            $service = $this->stack($stack, $id, $name, $ref, $containers);
            $projects[] = new SourceProject(ref: $ref, name: $name.$suffix, environments: [
                new SourceEnvironment(ref: $ref, name: 'production', isProduction: true, services: [$service]),
            ]);
            $this->progress->report(DiscoveryPhase::Services, ++$this->done, $this->total);
        }

        return $projects;
    }

    /**
     * @param  array<array-key, mixed>  $stack
     * @param  list<array<array-key, mixed>>  $containers
     *
     * @throws SourceReaderFailed
     */
    private function stack(array $stack, int $id, string $name, string $ref, array $containers): SourceService
    {
        $file = $this->api->get($this->connection, "/stacks/{$id}/file", optional: true);
        $content = $file === null ? null : V::string($file, 'StackFileContent');
        $unsupported = [];
        $git = null;

        if ($content === null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Portainer didn’t hand out the stack’s Compose file (a git stack whose file changed since its last deploy). Redeploy it in Portainer, then import again.');
        }

        if (V::int($stack, 'Type') === self::SWARM_STACK) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Deployed as a Docker Swarm stack: deploy settings in the file are not imported.');
        }

        if (is_array($stack['AdditionalFiles'] ?? null) && $stack['AdditionalFiles'] !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Its additional Compose files aren’t imported, only '.(V::string($stack, 'EntryPoint') ?? 'the main file').'.');
        }

        $config = V::object($stack, 'GitConfig');

        if (($url = V::string($config, 'URL')) !== null) {
            $reference = V::string($config, 'ReferenceName');
            $path = V::string($config, 'ConfigFilePath') ?? '';
            $folder = dirname($path);
            $git = V::git($url, $reference === null ? null : preg_replace('#^refs/heads/#', '', $reference), $folder === '.' ? '' : trim($folder, '/'));
        }

        $variables = [];

        foreach (V::rows($stack, 'Env') as $pair) {
            $key = V::string($pair, 'name');

            if ($key !== null) {
                $variables[] = new SourceVariable($key, $this->values->seal(is_scalar($pair['value'] ?? null) ? (string) $pair['value'] : ''));
            }
        }

        // The stack's containers: how others reach its services (`<stack>-<service>-1`).
        $hostnames = [];

        foreach ($containers as $container) {
            if (V::string(V::object($container, 'Labels'), 'com.docker.compose.project') === $name) {
                array_push($hostnames, ...array_map(static fn (string $n): string => ltrim($n, '/'), array_values(array_filter(V::object($container, 'Names'), is_string(...)))));
            }
        }

        return new SourceService(
            ref: $ref,
            name: $name,
            kind: SourceServiceKind::Compose,
            git: $git instanceof SourceGit ? $git : null,
            compose: $content === null ? null : new SourceCompose($this->values->seal($content), V::string($stack, 'ProjectPath') === null ? null : V::string($stack, 'ProjectPath').'/'.(V::string($stack, 'EntryPoint') ?? 'docker-compose.yml')),
            domains: $content === null ? [] : $this->stackDomains($content, $name, $unsupported),
            variables: $variables,
            hostnames: array_values(array_unique($hostnames)),
            unsupported: $unsupported,
        );
    }

    /**
     * The domains the stack's services carry in their proxy labels.
     *
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceDomain>
     */
    private function stackDomains(string $content, string $name, array &$unsupported): array
    {
        try {
            $yaml = RepositoryYaml::parse($content, "the Compose file of {$name}", self::MAX_COMPOSE_BYTES);
        } catch (ConfigFileInvalid) {
            // The Compose import reads the file again and says what is wrong with it.
            return [];
        }

        $domains = [];

        foreach (V::object($yaml, 'services') as $service => $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $labels = PortainerContainers::labels($definition['labels'] ?? []);
            $env = PortainerContainers::labels($definition['environment'] ?? []);
            $proxy = ProxyLabels::read($labels, $env);

            foreach (PortainerContainers::domains($proxy, (string) $service, $unsupported) as $domain) {
                $domain->composeService = (string) $service;
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    /**
     * The containers outside Portainer's stacks.
     *
     * @param  list<array<array-key, mixed>>  $stacks
     * @param  list<array<array-key, mixed>>  $containers
     * @return list<SourceProject>
     *
     * @throws SourceReaderFailed
     */
    private function containers(int $endpoint, array $stacks, array $containers, string $publicHost, string $suffix): array
    {
        $stackNames = array_values(array_filter(array_map(static fn (array $stack): ?string => V::string($stack, 'Name'), $stacks)));
        $reader = new PortainerContainers($this->api, $this->connection, $this->values, $endpoint, $publicHost);
        /** @var array<string, array{name: string, services: list<SourceService>, databases: list<SourceDatabase>}> $groups */
        $groups = [];

        foreach ($containers as $row) {
            $labels = V::object($row, 'Labels');
            $project = V::string($labels, 'com.docker.compose.project') ?? V::string($labels, 'com.docker.stack.namespace');

            if (($project !== null && in_array($project, $stackNames, true)) || strtolower((string) V::string($labels, 'com.docker.compose.oneoff')) === 'true') {
                $this->progress->report(DiscoveryPhase::Services, ++$this->done, $this->total);

                continue;
            }

            $item = $reader->read($row);
            $this->progress->report($item instanceof SourceDatabase ? DiscoveryPhase::Databases : DiscoveryPhase::Services, ++$this->done, $this->total);

            if ($item === null) {
                continue;
            }

            [$key, $label] = match (true) {
                $project !== null => ["{$endpoint}:compose:{$project}", $project],
                $reader->networks !== [] => ["{$endpoint}:network:{$reader->networks[0]}", $reader->networks[0]],
                default => ["{$endpoint}:container:{$item->name}", $item->name],
            };

            if ($project !== null) {
                $this->warnings[] = "The Compose project {$project} wasn’t deployed through Portainer, so launchroom read it from its containers.";
            }

            // A container on several of the user's networks joins the group of the first one that already exists.
            foreach ($reader->networks as $network) {
                if ($project === null && isset($groups["{$endpoint}:network:{$network}"])) {
                    [$key, $label] = ["{$endpoint}:network:{$network}", $network];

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

        array_push($this->warnings, ...$reader->warnings);
        $projects = [];

        foreach ($groups as $ref => $group) {
            $projects[] = new SourceProject(ref: $ref, name: $group['name'].$suffix, environments: [
                new SourceEnvironment(ref: $ref, name: 'production', isProduction: true, services: $group['services'], databases: $group['databases']),
            ]);
        }

        return $projects;
    }

    /**
     * @param  array<array-key, mixed>|null  $answer
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function rows(?array $answer): array
    {
        if ($answer === null || ! array_is_list($answer)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Portainer answered in a shape launchroom doesn’t know. Check that it runs a current version.');
        }

        return array_values(array_filter($answer, is_array(...)));
    }
}
