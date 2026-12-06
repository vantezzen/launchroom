<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Render;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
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
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Enums\VariableType;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\ConnectionString;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use App\Support\Services\ConfigFileRules;
use Carbon\CarbonImmutable;

/**
 * One reading of a Render workspace (docs/25 §2.2): projects and their
 * environments, services (web, private, background worker, cron job,
 * static site) with their variables, secret files, custom domains and
 * redirect rules, environment groups, Postgres with its connection info
 * and Key Value. Values are sealed as they are read.
 *
 * A project's environments become environments (the one named like
 * production is production); a resource outside a project is a project
 * of its own (links join it with what uses it). Environment groups are
 * shared variables the linked services reference; secret files become
 * config files under /etc/secrets.
 */
final class RenderDiscovery
{
    private const int GIB = 1073741824;

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $sourceHosts = ['.onrender.com', '.render.com'];

    private int $done = 0;

    public function __construct(
        private readonly RenderApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
        private readonly string $account = 'Render',
    ) {}

    /**
     * @param  list<string>  $owners  workspace ids
     *
     * @throws SourceReaderFailed
     */
    public function run(array $owners): SourceInventory
    {
        $projects = [];

        foreach ($owners as $owner) {
            array_push($projects, ...$this->owner($owner));
        }

        return new SourceInventory(
            source: ImportSourceKind::Render,
            account: $this->account,
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $projects,
            sourceHosts: array_values(array_unique($this->sourceHosts)),
            warnings: $this->warnings,
        );
    }

    /**
     * @return list<SourceProject>
     *
     * @throws SourceReaderFailed
     */
    private function owner(string $owner): array
    {
        $this->tick(DiscoveryPhase::Projects);
        $projectRows = $this->api->list($this->connection, '/projects', 'project', ['ownerId' => $owner]);

        /** @var array<string, array{project: string, name: string, production: bool}> $environments environment id => where it belongs */
        $environments = [];
        /** @var array<string, array{name: string, environments: list<string>}> $projects */
        $projects = [];

        foreach ($projectRows as $row) {
            $id = V::string($row, 'id');

            if ($id === null) {
                continue;
            }

            $rows = $this->api->list($this->connection, '/environments', 'environment', ['projectId' => $id]);
            $this->tick(DiscoveryPhase::Projects);
            $production = array_find($rows, static fn (array $env): bool => preg_match('/^prod/i', (string) V::string($env, 'name')) === 1) ?? ($rows[0] ?? null);
            $projects[$id] = ['name' => V::string($row, 'name') ?? $id, 'environments' => []];

            foreach ($rows as $env) {
                if (($envId = V::string($env, 'id')) !== null) {
                    $environments[$envId] = ['project' => $id, 'name' => V::string($env, 'name') ?? $envId, 'production' => $env === $production];
                    $projects[$id]['environments'][] = $envId;
                }
            }
        }

        $services = $this->api->list($this->connection, '/services', 'service', ['ownerId' => $owner, 'includePreviews' => 'false']);
        $postgres = $this->api->list($this->connection, '/postgres', 'postgres', ['ownerId' => $owner, 'includeReplicas' => 'false']);
        $keyValues = $this->api->list($this->connection, '/key-value', 'keyValue', ['ownerId' => $owner]);
        $groups = $this->groups($owner);
        $this->tick(DiscoveryPhase::Services, 4);

        /** @var array<string, array{services: list<SourceService>, databases: list<SourceDatabase>, shared: array<string, SourceVariable>}> $items environment key => items */
        $items = [];
        /** @var array<string, array{name: string, isProduction: bool, project: string, projectName: string}> $keys environment key => facts */
        $keys = [];

        $place = function (array $row) use ($environments, $projects, &$keys): string {
            $env = V::string($row, 'environmentId');

            if ($env !== null && isset($environments[$env])) {
                $at = $environments[$env];
                $keys[$env] = ['name' => $at['name'], 'isProduction' => $at['production'], 'project' => $at['project'], 'projectName' => $projects[$at['project']]['name']];

                return $env;
            }

            // Outside a project: a project of its own.
            $id = (string) V::string($row, 'id');
            $keys[$id] = ['name' => 'production', 'isProduction' => true, 'project' => $id, 'projectName' => V::string($row, 'name') ?? $id];

            return $id;
        };

        foreach ($postgres as $row) {
            if (V::string($row, 'id') !== null) {
                $items[$place($row)]['databases'][] = $this->postgres($row);
            }
        }

        foreach ($keyValues as $row) {
            if (V::string($row, 'id') !== null) {
                $items[$place($row)]['databases'][] = $this->keyValue($row);
            }
        }

        foreach ($services as $row) {
            if (V::string($row, 'id') === null || V::string($row, 'name') === null) {
                continue;
            }

            $key = $place($row);
            $items[$key]['shared'] ??= [];
            $items[$key]['services'][] = $this->service($row, $groups, $items[$key]['shared']);
        }

        return $this->assemble($items, $keys);
    }

    /**
     * Environment groups with their values, by id.
     *
     * @return array<string, array{name: string, vars: array<string, string>, files: array<string, string>, links: list<string>}>
     *
     * @throws SourceReaderFailed
     */
    private function groups(string $owner): array
    {
        $groups = [];

        foreach ($this->api->list($this->connection, '/env-groups', 'envGroup', ['ownerId' => $owner]) as $row) {
            $id = V::string($row, 'id');

            if ($id === null) {
                continue;
            }

            $group = $this->api->object($this->connection, '/env-groups/'.rawurlencode($id)) ?? $row;
            $this->tick(DiscoveryPhase::Variables);
            $name = V::string($group, 'name') ?? $id;

            if (! array_key_exists('envVars', $group)) {
                $this->warnings[] = "Render didn’t hand out the values of the environment group {$name}; its variables aren’t imported.";
            }

            $vars = [];

            foreach (V::rows($group, 'envVars') as $var) {
                $key = V::string($var, 'key');

                if ($key !== null && is_string($var['value'] ?? null)) {
                    $vars[$key] = $this->values->seal($var['value']);
                }
            }

            $files = [];

            foreach (V::rows($group, 'secretFiles') as $file) {
                $fileName = V::string($file, 'name');

                if ($fileName !== null && is_string($file['content'] ?? null)) {
                    $files[$fileName] = $file['content'];
                }
            }

            $groups[$id] = [
                'name' => $name,
                'vars' => $vars,
                'files' => $files,
                'links' => array_values(array_filter(array_map(static fn (array $link): ?string => V::string($link, 'id'), V::rows($group, 'serviceLinks')), is_string(...))),
            ];
        }

        return $groups;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  array<string, array{name: string, vars: array<string, string>, files: array<string, string>, links: list<string>}>  $groups
     * @param  array<string, SourceVariable>  $shared  the environment's shared variables, by key (groups add theirs)
     *
     * @throws SourceReaderFailed
     */
    private function service(array $row, array $groups, array &$shared): SourceService
    {
        $id = (string) V::string($row, 'id');
        $name = (string) V::string($row, 'name');
        $type = V::string($row, 'type') ?? 'web_service';
        $details = V::object($row, 'serviceDetails');
        $env = V::object($details, 'envSpecificDetails');
        $runtime = V::string($details, 'runtime') ?? V::string($details, 'env');
        $this->tick(DiscoveryPhase::Services);

        $kind = match ($type) {
            'background_worker' => SourceServiceKind::Worker,
            'cron_job' => SourceServiceKind::Cron,
            'static_site' => SourceServiceKind::StaticSite,
            default => SourceServiceKind::App,
        };
        $repo = V::string($row, 'repo');
        $image = V::string($row, 'imagePath');
        $docker = $runtime === 'docker';

        if ($runtime === 'image' || ($repo === null && $image !== null)) {
            $kind = $kind === SourceServiceKind::App || $kind === SourceServiceKind::StaticSite ? SourceServiceKind::Image : $kind;
        }

        $unsupported = [];
        $autoscaling = V::object($details, 'autoscaling');
        $replicas = V::int($details, 'numInstances');

        if (V::bool($autoscaling, 'enabled')) {
            $min = V::int($autoscaling, 'min') ?? 1;
            $replicas = $min;
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Autoscales between '.$min.' and '.(V::int($autoscaling, 'max') ?? $min)." instances at Render; launchroom runs {$min}. Change the replicas after the import.");
        }

        if (V::string($row, 'suspended') === 'suspended') {
            $this->warnings[] = "{$name} is suspended at Render; it is imported and starts here.";
        }

        if (in_array(V::string(V::object($details, 'previews'), 'generation'), ['automatic', 'manual'], true) || V::string($details, 'pullRequestPreviewsEnabled') === 'yes') {
            $this->warnings[] = "{$name} makes preview environments at Render; launchroom makes its own previews of pull requests.";
        }

        $port = V::int(V::rows($details, 'openPorts')[0] ?? [], 'port');
        $slug = V::string($row, 'slug');
        $variables = $this->variables($id, $name, $groups, $shared);
        $volumes = [...$this->disk($details), ...$this->secretFiles($id, $name, $groups, $unsupported)];

        if ($type === 'static_site') {
            foreach ($this->api->list($this->connection, '/services/'.rawurlencode($id).'/routes', 'route') as $route) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::PathRouting, ucfirst(V::string($route, 'type') ?? 'redirect').' '.(V::string($route, 'source') ?? '').' → '.(V::string($route, 'destination') ?? '').': add it to the app or its proxy rules.');
            }

            $this->tick(DiscoveryPhase::Domains);
        }

        return new SourceService(
            ref: $id,
            name: $name,
            kind: $kind,
            git: $repo === null ? null : self::git($repo, V::string($row, 'branch'), V::string($row, 'rootDir')),
            image: $kind === SourceServiceKind::Image || ($repo === null && $image !== null) ? ($image === null ? null : new SourceImage($image, V::object($row, 'registryCredential') !== [])) : null,
            build: match (true) {
                $docker => new SourceBuild(SourceBuilder::Dockerfile, dockerfile: $this->relative(V::string($env, 'dockerfilePath')) ?? 'Dockerfile'),
                $type === 'static_site' => new SourceBuild(SourceBuilder::StaticFiles, buildCommand: V::string($details, 'buildCommand')),
                default => new SourceBuild(SourceBuilder::Auto, buildCommand: V::string($env, 'buildCommand')),
            },
            start: $docker ? V::string($env, 'dockerCommand') : V::string($env, 'startCommand'),
            release: V::string($env, 'preDeployCommand'),
            port: in_array($type, ['web_service', 'private_service'], true) ? $port : null,
            healthPath: V::string($details, 'healthCheckPath'),
            replicas: $replicas,
            schedule: $type === 'cron_job' ? V::string($details, 'schedule') : null,
            volumes: $volumes,
            domains: in_array($type, ['web_service', 'static_site'], true) ? $this->domains($id, V::string($details, 'url')) : [],
            variables: $variables,
            hostnames: match (true) {
                $slug === null => [],
                $port === null => [$slug],
                default => [$slug, "{$slug}:{$port}"],
            },
            unsupported: $unsupported,
        );
    }

    /**
     * The service's own variables, then a reference to the shared variable
     * for every key of a linked environment group it doesn't set itself
     * (Render lets the service's own value win).
     *
     * @param  array<string, array{name: string, vars: array<string, string>, files: array<string, string>, links: list<string>}>  $groups
     * @param  array<string, SourceVariable>  $shared
     * @return list<SourceVariable>
     *
     * @throws SourceReaderFailed
     */
    private function variables(string $id, string $name, array $groups, array &$shared): array
    {
        $variables = [];
        $own = [];

        foreach ($this->api->list($this->connection, '/services/'.rawurlencode($id).'/env-vars', 'envVar') as $var) {
            $key = V::string($var, 'key');

            if ($key === null || ! is_string($var['value'] ?? null)) {
                continue;
            }

            $own[$key] = true;
            $variables[] = new SourceVariable(key: $key, value: $this->values->seal($var['value']), secret: VariableType::suggestFor($key) === VariableType::Secret);
        }

        $this->tick(DiscoveryPhase::Variables);

        foreach ($groups as $group) {
            if (! in_array($id, $group['links'], true)) {
                continue;
            }

            foreach ($group['vars'] as $key => $ref) {
                if (isset($own[$key])) {
                    continue;
                }

                $existing = $shared[$key] ?? null;

                if ($existing === null) {
                    $shared[$key] = new SourceVariable(key: $key, value: $ref, secret: VariableType::suggestFor($key) === VariableType::Secret);
                } elseif (! hash_equals((string) $this->values->reveal($existing->value), (string) $this->values->reveal($ref))) {
                    $this->warnings[] = "{$key} is set differently by two environment groups {$name} uses; launchroom keeps the first one’s value.";
                }

                $own[$key] = true;
                $placeholder = '${{shared.'.$key.'}}';
                $variables[] = new SourceVariable(
                    key: $key,
                    value: $ref,
                    secret: VariableType::suggestFor($key) === VariableType::Secret,
                    template: $this->values->seal($placeholder),
                    references: [new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Value, key: $key, shared: true)],
                );
            }
        }

        return $variables;
    }

    /**
     * @param  array<array-key, mixed>  $details
     * @return list<SourceVolume>
     */
    private function disk(array $details): array
    {
        $disk = V::object($details, 'disk');
        $path = V::string($disk, 'mountPath');

        if ($path === null) {
            return [];
        }

        $size = V::int($disk, 'sizeGB');

        return [new SourceVolume(name: V::string($disk, 'name') ?? 'disk', mountPath: $path, sizeBytes: $size === null ? null : $size * self::GIB)];
    }

    /**
     * Secret files (the service's own and its environment groups') as
     * config files at /etc/secrets/<name>, where Render mounts them.
     * Larger or binary files can't be config files.
     *
     * @param  array<string, array{name: string, vars: array<string, string>, files: array<string, string>, links: list<string>}>  $groups
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceVolume>
     *
     * @throws SourceReaderFailed
     */
    private function secretFiles(string $id, string $name, array $groups, array &$unsupported): array
    {
        $files = [];

        foreach ($groups as $group) {
            if (in_array($id, $group['links'], true)) {
                $files = [...$files, ...$group['files']];
            }
        }

        foreach ($this->api->list($this->connection, '/services/'.rawurlencode($id).'/secret-files', 'secretFile') as $file) {
            $fileName = V::string($file, 'name');

            if ($fileName !== null && is_string($file['content'] ?? null)) {
                $files[$fileName] = $file['content'];
            }
        }

        $this->tick(DiscoveryPhase::Variables);
        $volumes = [];

        foreach ($files as $fileName => $content) {
            $fileName = (string) $fileName;

            if (preg_match('/^[A-Za-z0-9._-]{1,255}$/', $fileName) !== 1 || strlen($content) > ConfigFileRules::MAX_BYTES || ! mb_check_encoding($content, 'UTF-8')) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, "The secret file {$fileName} of {$name} is binary or larger than 64 KiB, so it isn’t imported. Add it as a volume file after the import.");

                continue;
            }

            $volumes[] = new SourceVolume(name: $fileName, mountPath: '/etc/secrets/'.$fileName, kind: SourceVolumeKind::File, content: $this->values->seal($content));
        }

        return $volumes;
    }

    /**
     * The service's onrender.com address (dropped) and its custom domains;
     * a domain Render redirects to another is a www redirect or a redirect.
     *
     * @return list<SourceDomain>
     *
     * @throws SourceReaderFailed
     */
    private function domains(string $id, ?string $url): array
    {
        $domains = [];
        $host = V::host($url);

        if ($host !== null) {
            $domains[] = new SourceDomain(hostname: $host, generated: true);
        }

        foreach ($this->api->list($this->connection, '/services/'.rawurlencode($id).'/custom-domains', 'customDomain') as $row) {
            $name = V::string($row, 'name');

            if ($name !== null) {
                $redirect = V::string($row, 'redirectForName');
                $domains[] = new SourceDomain(hostname: strtolower($name), redirectTo: $redirect === null ? null : strtolower($redirect));
            }
        }

        $this->tick(DiscoveryPhase::Domains);

        return $domains;
    }

    /**
     * @param  array<array-key, mixed>  $row
     *
     * @throws SourceReaderFailed
     */
    private function postgres(array $row): SourceDatabase
    {
        $id = (string) V::string($row, 'id');
        $name = V::string($row, 'name') ?? $id;
        $info = $this->api->object($this->connection, '/postgres/'.rawurlencode($id).'/connection-info') ?? [];
        $this->tick(DiscoveryPhase::Databases);
        $external = V::string($info, 'externalConnectionString');
        $internal = ConnectionString::parse((string) V::string($info, 'internalConnectionString'));
        $parsed = $external === null ? null : ConnectionString::parse($external);
        $allowList = array_values(array_filter(array_map(static fn (array $entry): ?string => V::string($entry, 'cidrBlock'), V::rows($row, 'ipAllowList')), is_string(...)));
        $open = array_any($allowList, static fn (string $cidr): bool => in_array($cidr, ['0.0.0.0/0', '::/0'], true));
        $user = V::string($row, 'databaseUser') ?? $parsed?->user;
        $password = V::string($info, 'password') ?? $parsed?->password;
        $hostnames = [];

        foreach ([$internal, $parsed] as $url) {
            if ($url instanceof ConnectionString) {
                $hostnames[] = $url->host;
                $hostnames[] = $url->host.':'.($url->port ?? 5432);
                $this->sourceHosts[] = $url->host;
            }
        }

        if (V::string($row, 'suspended') === 'suspended') {
            $this->warnings[] = "{$name} is suspended at Render, so its data can only be copied once it runs again.";
        }

        $size = V::int($row, 'diskSizeGB');

        return new SourceDatabase(
            ref: $id,
            name: $name,
            engine: SourceDatabaseEngine::Postgres,
            version: V::string($row, 'version'),
            hostnames: array_values(array_unique($hostnames)),
            databases: ($database = V::string($row, 'databaseName') ?? $parsed?->database()) === null ? [] : [$database],
            users: $user === null ? [] : [new SourceDatabaseUser($user, $password === null ? null : $this->values->seal($password))],
            access: new DataAccess(
                url: $external === null ? null : $this->values->seal($external),
                public: $external !== null && $open,
                unlock: $open ? null : DataUnlock::RenderIpAllowList,
                allowList: $allowList,
            ),
            sizeBytes: $size === null ? null : $size * self::GIB,
        );
    }

    /**
     * Key Value (Redis-compatible; Valkey since version 8). A `noeviction`
     * policy means it holds data that must survive (a queue).
     *
     * @param  array<array-key, mixed>  $row
     *
     * @throws SourceReaderFailed
     */
    private function keyValue(array $row): SourceDatabase
    {
        $id = (string) V::string($row, 'id');
        $info = $this->api->object($this->connection, '/key-value/'.rawurlencode($id).'/connection-info') ?? [];
        $this->tick(DiscoveryPhase::Databases);
        $hostnames = [];

        foreach (['internalConnectionString', 'externalConnectionString'] as $field) {
            $url = ConnectionString::parse((string) V::string($info, $field));

            if ($url instanceof ConnectionString) {
                $hostnames[] = $url->host;
                $hostnames[] = $url->host.':'.($url->port ?? 6379);
                $this->sourceHosts[] = $url->host;
            }
        }

        $version = V::string($row, 'version');
        $external = V::string($info, 'externalConnectionString');

        return new SourceDatabase(
            ref: $id,
            name: V::string($row, 'name') ?? $id,
            engine: $version !== null && (str_contains(strtolower($version), 'valkey') || (int) $version >= 8) ? SourceDatabaseEngine::Valkey : SourceDatabaseEngine::Redis,
            version: $version === null ? null : (preg_match('/(\d+(?:\.\d+)?)/', $version, $m) === 1 ? $m[1] : null),
            hostnames: array_values(array_unique($hostnames)),
            access: new DataAccess(url: $external === null ? null : $this->values->seal($external)),
            persistent: V::string(V::object($row, 'options'), 'maxmemoryPolicy') === 'noeviction',
        );
    }

    /**
     * @param  array<string, array{services?: list<SourceService>, databases?: list<SourceDatabase>, shared?: array<string, SourceVariable>}>  $items
     * @param  array<string, array{name: string, isProduction: bool, project: string, projectName: string}>  $keys
     * @return list<SourceProject>
     */
    private function assemble(array $items, array $keys): array
    {
        /** @var array<string, array{name: string, environments: list<SourceEnvironment>}> $projects */
        $projects = [];

        foreach ($keys as $key => $facts) {
            $projects[$facts['project']] ??= ['name' => $facts['projectName'], 'environments' => []];
            $environment = new SourceEnvironment(
                ref: (string) $key,
                name: $facts['name'],
                isProduction: $facts['isProduction'],
                services: $items[$key]['services'] ?? [],
                databases: $items[$key]['databases'] ?? [],
                sharedVariables: array_values($items[$key]['shared'] ?? []),
            );

            // Production first: the planner treats the first as production when none is marked.
            if ($facts['isProduction']) {
                array_unshift($projects[$facts['project']]['environments'], $environment);
            } else {
                $projects[$facts['project']]['environments'][] = $environment;
            }
        }

        return array_map(static fn (string $ref, array $project): SourceProject => new SourceProject($ref, $project['name'], $project['environments']), array_keys($projects), $projects);
    }

    /**
     * `https://github.com/acme/api` → github `acme/api`; other hosts keep the URL.
     */
    public static function git(string $repo, ?string $branch, ?string $root): SourceGit
    {
        $root = trim((string) $root, '/');
        $parsed = parse_url($repo);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $path = trim((string) ($parsed['path'] ?? ''), '/');
        $path = (string) preg_replace('/\.git$/', '', $path);
        $provider = match ($host) {
            'github.com', 'www.github.com' => 'github',
            'gitlab.com', 'www.gitlab.com' => 'gitlab',
            'bitbucket.org', 'www.bitbucket.org' => 'bitbucket',
            default => null,
        };

        return $provider !== null && preg_match('#^[^/]+/[^/]+$#', $path) === 1
            ? new SourceGit($provider, $path, $branch, $root)
            : new SourceGit('git', $repo, $branch, $root);
    }

    /** `./Dockerfile` → `Dockerfile`. */
    private function relative(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        $path = (string) preg_replace('#^\./#', '', $path);

        return $path === '' ? null : $path;
    }

    private function tick(DiscoveryPhase $phase, int $requests = 1): void
    {
        $this->done += $requests;
        $this->progress->report($phase, $this->done);
    }
}
