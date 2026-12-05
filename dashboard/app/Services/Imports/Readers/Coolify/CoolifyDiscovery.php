<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Coolify;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceBackupFile;
use App\Data\Imports\SourceBackupStorage;
use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceCompose;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Enums\VariableType;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * One Coolify discovery: projects and environments, then the resources of
 * each environment, sealing every value as it reads it.
 */
final class CoolifyDiscovery
{
    /**
     * Standalone database types: engine and the row's user, password and
     * database fields (Redis-likes keep the password in their variables).
     */
    private const array DATABASES = [
        'standalone-postgresql' => [SourceDatabaseEngine::Postgres, 'postgres_user', 'postgres_password', 'postgres_db', null],
        'standalone-mysql' => [SourceDatabaseEngine::MySql, 'mysql_user', 'mysql_password', 'mysql_database', 'mysql_root_password'],
        'standalone-mariadb' => [SourceDatabaseEngine::MariaDb, 'mariadb_user', 'mariadb_password', 'mariadb_database', 'mariadb_root_password'],
        'standalone-mongodb' => [SourceDatabaseEngine::MongoDb, 'mongo_initdb_root_username', 'mongo_initdb_root_password', 'mongo_initdb_database', null],
        'standalone-redis' => [SourceDatabaseEngine::Redis, null, 'redis_password', null, null],
        'standalone-keydb' => [SourceDatabaseEngine::KeyDb, null, 'keydb_password', null, null],
        'standalone-dragonfly' => [SourceDatabaseEngine::Dragonfly, null, 'dragonfly_password', null, null],
        'standalone-clickhouse' => [SourceDatabaseEngine::ClickHouse, 'clickhouse_admin_user', 'clickhouse_admin_password', 'clickhouse_db', null],
    ];

    /** `{{project.KEY}}`, `{{environment.KEY}}`, `{{team.KEY}}`, `{{server.KEY}}` (Coolify's shared variables). */
    private const string SHARED = '/\{\{\s*(project|environment|team|server)\.([A-Za-z0-9_]+)\s*\}\}/';

    /** `${KEY}`: another variable of the same resource. */
    private const string OWN = '/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/';

    /** Newest backup files kept per database. */
    private const int BACKUP_FILES = 3;

    /** @var list<string> */
    public array $warnings = [];

    /** @var array<string, SourceBackupStorage|null> */
    private array $storages = [];

    /** @var list<string> */
    private array $publicHosts = [];

    private int $done = 0;

    private readonly int $total;

    /**
     * @param  list<array<array-key, mixed>>  $servers
     * @param  array<string, list<array<array-key, mixed>>>  $resources  applications, databases and services lists
     */
    public function __construct(
        private readonly CoolifyApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
        private readonly array $servers,
        private readonly array $resources,
    ) {
        $this->total = array_sum(array_map(count(...), $resources));
    }

    /**
     * @throws SourceReaderFailed
     */
    public function project(string $uuid): SourceProject
    {
        $project = $this->object($this->api->get($this->connection, '/projects/'.$uuid));
        $projectShared = $this->sharedValues($this->api->optional($this->connection, '/projects/'.$uuid.'/envs'));
        $environments = [];

        foreach (V::rows($project, 'environments') as $environment) {
            $name = V::string($environment, 'name') ?? 'production';
            $environmentShared = $this->sharedValues($this->api->optional($this->connection, '/projects/'.$uuid.'/environments/'.rawurlencode($name).'/envs'));
            $environments[] = $this->environment($environment, $projectShared, $environmentShared);
        }

        if ($environments !== [] && ! array_find($environments, static fn (SourceEnvironment $environment): bool => $environment->isProduction) instanceof SourceEnvironment) {
            $environments[0]->isProduction = true;
        }

        return new SourceProject(ref: $uuid, name: V::string($project, 'name') ?? $uuid, environments: $environments);
    }

    /**
     * Hosts that mean "still at Coolify" in a value: the panel, the servers'
     * addresses and the generated domains' suffixes.
     *
     * @return list<string>
     */
    public function sourceHosts(?string $panelHost): array
    {
        $hosts = [$panelHost, ...$this->publicHosts, '.sslip.io', '.nip.io', '.traefik.me'];

        foreach ($this->servers as $server) {
            $settings = V::object($server, 'settings');
            $hosts[] = V::string($server, 'ip');
            $hosts[] = V::string($settings, 'public_ipv4');
            $hosts[] = V::string($settings, 'public_ipv6');
            $hosts[] = ($wildcard = V::host(V::string($settings, 'wildcard_domain'))) === null ? null : '.'.$wildcard;
        }

        return array_values(array_unique(array_filter($hosts, static fn (?string $host): bool => ! in_array($host, [null, '', 'host.docker.internal'], true))));
    }

    /**
     * @param  array<array-key, mixed>  $environment
     * @param  array<string, array{string, bool}>  $projectShared
     * @param  array<string, array{string, bool}>  $environmentShared
     *
     * @throws SourceReaderFailed
     */
    private function environment(array $environment, array $projectShared, array $environmentShared): SourceEnvironment
    {
        $id = V::int($environment, 'id');
        $shared = ['project' => $projectShared, 'environment' => $environmentShared];
        $services = [];
        $databases = [];

        foreach ($this->resources['applications'] ?? [] as $row) {
            if (V::int($row, 'environment_id') === $id && ($uuid = V::string($row, 'uuid')) !== null) {
                $services[] = $this->application($uuid, $shared);
            }
        }

        foreach ($this->resources['services'] ?? [] as $row) {
            if (V::int($row, 'environment_id') === $id && ($uuid = V::string($row, 'uuid')) !== null) {
                $services[] = $this->service($uuid, $shared);
            }
        }

        foreach ($this->resources['databases'] ?? [] as $row) {
            if (V::int($row, 'environment_id') === $id && ($uuid = V::string($row, 'uuid')) !== null) {
                $databases[] = $this->database($uuid);
            }
        }

        foreach (array_keys(array_intersect_key($projectShared, $environmentShared)) as $key) {
            $this->warnings[] = "{$key} is a shared variable of the project and of the environment ".(V::string($environment, 'name') ?? '').' in Coolify; launchroom keeps the environment’s value.';
        }

        $sharedVariables = [];

        foreach ([...$projectShared, ...$environmentShared] as $key => [$value, $locked]) {
            $sharedVariables[] = $locked
                ? new SourceVariable(key: $key, readable: false, secret: true)
                : new SourceVariable(key: $key, value: $this->values->seal($value), secret: VariableType::suggestFor($key) === VariableType::Secret);
        }

        $name = V::string($environment, 'name') ?? 'production';

        return new SourceEnvironment(
            ref: V::string($environment, 'uuid') ?? (string) $id,
            name: $name,
            isProduction: strtolower($name) === 'production',
            services: $services,
            databases: $databases,
            sharedVariables: $sharedVariables,
        );
    }

    /**
     * @param  array<string, array<string, array{string, bool}>>  $shared
     *
     * @throws SourceReaderFailed
     */
    private function application(string $uuid, array $shared): SourceService
    {
        $app = $this->object($this->api->get($this->connection, '/applications/'.$uuid));
        $settings = V::object($app, 'settings');
        $name = V::string($app, 'name') ?? $uuid;
        $buildPack = V::string($app, 'build_pack') ?? 'nixpacks';
        $unsupported = [];

        $git = $buildPack === 'dockerimage' ? null : $this->git($app);
        $image = $buildPack === 'dockerimage' && ($reference = V::string($app, 'docker_registry_image_name')) !== null
            ? new SourceImage($reference.(($tag = V::string($app, 'docker_registry_image_tag')) === null ? '' : ':'.$tag))
            : null;

        if (! $git instanceof SourceGit && ! $image instanceof SourceImage && $buildPack !== 'dockercompose') {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::NoSource, 'Built from a Dockerfile pasted into Coolify, with no repository to build from again.');
        }

        $build = $git instanceof SourceGit ? new SourceBuild(
            builder: match ($buildPack) {
                'dockerfile' => SourceBuilder::Dockerfile,
                'railpack' => SourceBuilder::Railpack,
                'static' => SourceBuilder::StaticFiles,
                default => SourceBuilder::Nixpacks,
            },
            dockerfile: $buildPack === 'dockerfile' ? ltrim((string) V::string($app, 'dockerfile_location'), '/') ?: null : null,
            target: $buildPack === 'dockerfile' ? V::string($app, 'dockerfile_target_build') : null,
            installCommand: V::string($app, 'install_command'),
            buildCommand: V::string($app, 'build_command'),
        ) : null;

        if (V::string($app, 'post_deployment_command') !== null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'The post-deployment command isn’t imported.');
        }

        if (V::bool($app, 'is_http_basic_auth_enabled')) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::BasicAuth, 'Password protection (basic auth) isn’t imported.');
        }

        if (V::string($app, 'custom_docker_run_options') !== null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Custom docker run options aren’t imported.');
        }

        if (V::bool($settings, 'is_gpu_enabled')) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Gpu, 'Uses a GPU.');
        }

        $previews = V::bool($settings, 'is_preview_deployments_enabled');
        $variables = $this->variables($this->list($this->api->get($this->connection, '/applications/'.$uuid.'/envs')), $shared, $name, $previews);
        $ports = array_values(array_filter(array_map(trim(...), explode(',', (string) V::string($app, 'ports_exposes'))), ctype_digit(...)));
        $this->tick(DiscoveryPhase::Services);

        return new SourceService(
            ref: $uuid,
            name: $name,
            kind: match (true) {
                $buildPack === 'dockercompose' => SourceServiceKind::Compose,
                $image instanceof SourceImage => SourceServiceKind::Image,
                $buildPack === 'static' || V::bool($settings, 'is_static') => SourceServiceKind::StaticSite,
                default => SourceServiceKind::App,
            },
            git: $git,
            image: $image,
            build: $build,
            compose: $buildPack === 'dockercompose' && ($raw = V::string($app, 'docker_compose_raw')) !== null ? new SourceCompose($this->values->seal($raw), V::string($app, 'docker_compose_location')) : null,
            start: V::string($app, 'start_command'),
            release: V::string($app, 'pre_deployment_command'),
            port: $ports === [] ? null : (int) $ports[0],
            healthPath: V::bool($app, 'health_check_enabled') ? V::string($app, 'health_check_path') : null,
            tasks: $this->tasks('/applications/'.$uuid.'/scheduled-tasks'),
            volumes: $this->storages('/applications/'.$uuid.'/storages'),
            domains: $buildPack === 'dockercompose' ? $this->composeDomains($app) : $this->domains(V::string($app, 'fqdn'), V::string($app, 'redirect'), null, $unsupported),
            variables: $variables,
            hostnames: array_values(array_unique(array_filter([$uuid, V::string($settings, 'custom_internal_name'), ...array_map(trim(...), explode(',', (string) V::string($app, 'custom_network_aliases')))]))),
            unsupported: $unsupported,
        );
    }

    /**
     * A Service: a Compose stack Coolify runs (often a one-click template).
     *
     * @param  array<string, array<string, array{string, bool}>>  $shared
     *
     * @throws SourceReaderFailed
     */
    private function service(string $uuid, array $shared): SourceService
    {
        $service = $this->object($this->api->get($this->connection, '/services/'.$uuid));
        $name = V::string($service, 'name') ?? $uuid;
        $raw = V::string($service, 'docker_compose_raw');
        $domains = [];
        $unsupported = [];

        foreach (V::rows($service, 'applications') as $child) {
            array_push($domains, ...$this->domains(V::string($child, 'fqdn'), V::string($child, 'redirect'), V::string($child, 'name'), $unsupported));
        }

        foreach (V::rows($service, 'databases') as $child) {
            if (V::bool($child, 'is_public')) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'The database '.(V::string($child, 'name') ?? '').' in this stack is public at Coolify; launchroom keeps it private.');
            }
        }

        // SERVICE_FQDN_* and SERVICE_URL_* are Coolify's generated addresses; the domains above replace them.
        $envs = array_values(array_filter(
            $this->list($this->api->get($this->connection, '/services/'.$uuid.'/envs')),
            static fn (array $row): bool => preg_match('/^SERVICE_(FQDN|URL)_/', (string) V::string($row, 'key')) !== 1,
        ));
        $this->tick(DiscoveryPhase::Services);

        return new SourceService(
            ref: $uuid,
            name: $name,
            kind: SourceServiceKind::Compose,
            compose: $raw === null ? null : new SourceCompose($this->values->seal($raw)),
            tasks: $this->tasks('/services/'.$uuid.'/scheduled-tasks'),
            domains: $domains,
            variables: $this->variables($envs, $shared, $name, false),
            unsupported: $unsupported,
        );
    }

    /**
     * @throws SourceReaderFailed
     */
    private function database(string $uuid): SourceDatabase
    {
        $row = $this->object($this->api->get($this->connection, '/databases/'.$uuid));
        $type = V::string($row, 'database_type') ?? '';
        $name = V::string($row, 'name') ?? $uuid;
        $image = V::string($row, 'image');
        [$engine, $userField, $passwordField, $databaseField, $rootField] = self::DATABASES[$type] ?? [SourceDatabaseEngine::Sqlite, null, null, null, null];

        $user = $userField === null ? null : V::string($row, $userField);
        $password = $passwordField === null ? null : V::string($row, $passwordField);

        if ($engine->isCache()) {
            // Since Coolify 4.0.0-beta.360 the Redis login lives in the database's variables.
            foreach ($this->list($this->api->get($this->connection, '/databases/'.$uuid.'/envs')) as $env) {
                match (V::string($env, 'key')) {
                    'REDIS_PASSWORD' => $password = V::string($env, 'real_value') ?? V::string($env, 'value') ?? $password,
                    'REDIS_USERNAME' => $user = V::string($env, 'real_value') ?? V::string($env, 'value') ?? $user,
                    default => null,
                };
            }

            $user ??= 'default';
        }

        $users = [];

        if ($rootField !== null && ($root = V::string($row, $rootField)) !== null) {
            $users[] = new SourceDatabaseUser('root', $this->values->seal($root));
        }

        if ($user !== null) {
            $users[] = new SourceDatabaseUser($user, $password === null ? null : $this->values->seal($password));
        }

        $public = V::bool($row, 'is_public') && V::string($row, 'external_db_url') !== null;
        $url = $public ? V::string($row, 'external_db_url') : V::string($row, 'internal_db_url');
        $hostnames = [$uuid];

        if ($public && ($host = V::host($url)) !== null && ($port = V::int($row, 'public_port')) !== null) {
            $hostnames[] = "{$host}:{$port}";
            $this->publicHosts[] = $host;
        }

        $this->tick(DiscoveryPhase::Databases);

        return new SourceDatabase(
            ref: $uuid,
            name: $name,
            engine: $engine,
            version: V::version($image),
            image: $image,
            flavour: $engine === SourceDatabaseEngine::Postgres ? V::flavour($image) : null,
            hostnames: $hostnames,
            databases: $databaseField !== null && ($database = V::string($row, $databaseField)) !== null ? [$database] : [],
            users: $users,
            access: new DataAccess(
                url: $url === null ? null : $this->values->seal($url),
                public: $public,
                unlock: $public ? null : DataUnlock::CoolifyMakePublic,
                backups: $engine->dumpEngine() === null ? [] : $this->backups($uuid),
            ),
        );
    }

    /**
     * The newest dumps Coolify uploaded to S3 (`<bucket>/data/coolify/backups/…`,
     * the execution's local path without its leading slash).
     *
     * @return list<SourceBackupFile>
     *
     * @throws SourceReaderFailed
     */
    private function backups(string $uuid): array
    {
        $files = [];
        $listed = $this->api->optional($this->connection, '/databases/'.$uuid.'/backups');

        foreach (is_array($listed) ? array_filter($listed, is_array(...)) : [] as $backup) {
            if (! V::bool($backup, 'save_s3') || ($storageUuid = V::string($backup, 's3_storage_uuid')) === null) {
                continue;
            }

            $storage = $this->storage($storageUuid);

            if (! $storage instanceof SourceBackupStorage) {
                continue;
            }

            foreach (V::rows($backup, 'executions') as $execution) {
                $path = V::string($execution, 'filename');

                if ($path === null || V::string($execution, 'status') !== 'success' || ($execution['s3_uploaded'] ?? null) !== true || V::bool($execution, 's3_storage_deleted')) {
                    continue;
                }

                $files[] = new SourceBackupFile(
                    objectKey: ltrim($path, '/'),
                    storage: $storage,
                    sizeBytes: V::int($execution, 'size'),
                    takenAt: V::string($execution, 'finished_at') ?? V::string($execution, 'created_at'),
                    database: V::string($execution, 'database_name'),
                );
            }
        }

        usort($files, static fn (SourceBackupFile $a, SourceBackupFile $b): int => strcmp((string) $b->takenAt, (string) $a->takenAt));

        return array_slice($files, 0, self::BACKUP_FILES);
    }

    /**
     * @throws SourceReaderFailed
     */
    private function storage(string $uuid): ?SourceBackupStorage
    {
        if (array_key_exists($uuid, $this->storages)) {
            return $this->storages[$uuid];
        }

        $row = $this->api->optional($this->connection, '/s3-storages/'.$uuid);
        $row = is_array($row) ? $row : [];
        $endpoint = V::string($row, 'endpoint');
        $bucket = V::string($row, 'bucket');
        $key = V::string($row, 'key');
        $secret = V::string($row, 'secret');

        return $this->storages[$uuid] = $endpoint === null || $bucket === null || $key === null || $secret === null ? null : new SourceBackupStorage(
            endpoint: str_contains($endpoint, '://') ? $endpoint : 'https://'.$endpoint,
            bucket: $bucket,
            accessKey: $this->values->seal($key),
            secretKey: $this->values->seal($secret),
            region: V::string($row, 'region'),
            pathStyle: V::bool($row, 'use_path_style_endpoint'),
        );
    }

    /**
     * Coolify's variables: locked ones (`is_shown_once`) never come back;
     * `{{project.KEY}}`/`{{environment.KEY}}` stay references to the shared
     * variable (its value rendered in `real_value`), `{{team.KEY}}` and
     * `{{server.KEY}}` are copied as their value, `${KEY}` reads another
     * variable of the same resource.
     *
     * @param  list<array<array-key, mixed>>  $rows
     * @param  array<string, array<string, array{string, bool}>>  $shared
     * @return list<SourceVariable>
     */
    private function variables(array $rows, array $shared, string $owner, bool $previews): array
    {
        $own = [];

        foreach ($rows as $row) {
            if (($key = V::string($row, 'key')) !== null && ! V::bool($row, 'is_preview')) {
                $own[$key] = true;
            }
        }

        $list = [];

        foreach ($rows as $row) {
            $key = V::string($row, 'key');
            $preview = V::bool($row, 'is_preview');

            if ($key === null || ($preview && ! $previews)) {
                continue;
            }

            if (V::bool($row, 'is_shown_once')) {
                $list[] = new SourceVariable(key: $key, readable: false, secret: true, preview: $preview);

                continue;
            }

            $raw = is_string($row['value'] ?? null) ? $row['value'] : '';
            $rendered = is_string($row['real_value'] ?? null) ? $row['real_value'] : $raw;
            $secret = VariableType::suggestFor($key) === VariableType::Secret;
            $references = [];

            if (! V::bool($row, 'is_literal')) {
                preg_match_all(self::SHARED, $raw, $sharedMatches, PREG_SET_ORDER);

                foreach ($sharedMatches as [$placeholder, $scope, $target]) {
                    if ($scope === 'team' || $scope === 'server') {
                        $this->warnings[] = "{$key} of {$owner} reads Coolify’s {$scope} variable {$target}; launchroom copies its value.";
                        $references = null;

                        break;
                    }

                    if (($shared[$scope][$target][1] ?? false) === true) {
                        $list[] = new SourceVariable(key: $key, readable: false, secret: true, preview: $preview);

                        continue 2;
                    }

                    $references[] = new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Value, key: $target, shared: true);
                }

                preg_match_all(self::OWN, $raw, $ownMatches, PREG_SET_ORDER);

                foreach ($references === null ? [] : $ownMatches as [$placeholder, $target]) {
                    if (isset($own[$target]) && $target !== $key) {
                        $references[] = new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Value, key: $target);
                    }
                }
            }

            $list[] = $references === null || $references === []
                ? new SourceVariable(key: $key, value: $this->values->seal($rendered), secret: $secret, preview: $preview)
                : new SourceVariable(key: $key, value: $this->values->seal($rendered), secret: $secret, template: $this->values->seal($raw), references: $references, preview: $preview);
        }

        return $list;
    }

    /**
     * Shared variables of one scope: key => [value, locked].
     *
     * @return array<string, array{string, bool}>
     */
    private function sharedValues(mixed $answer): array
    {
        $values = [];

        foreach (is_array($answer) ? array_filter($answer, is_array(...)) : [] as $row) {
            if (($key = V::string($row, 'key')) !== null) {
                $values[$key] = [is_string($row['real_value'] ?? null) ? $row['real_value'] : (is_string($row['value'] ?? null) ? $row['value'] : ''), V::bool($row, 'is_shown_once')];
            }
        }

        return $values;
    }

    /**
     * `fqdn` is a comma-separated list of URLs (`https://a.com,https://www.a.com:3000/api`);
     * `redirect` is `both`, `www` or `non-www`.
     *
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceDomain>
     */
    private function domains(?string $fqdn, ?string $redirect, ?string $composeService, array &$unsupported): array
    {
        $domains = [];
        $wildcards = array_filter(array_map(static fn (array $server): ?string => V::host(V::string(V::object($server, 'settings'), 'wildcard_domain')), $this->servers));

        foreach (array_filter(array_map(trim(...), explode(',', (string) $fqdn))) as $url) {
            $host = V::host($url);

            if ($host === null) {
                continue;
            }

            $path = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_PATH);
            $port = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_PORT);
            $generated = V::generated($host) || array_any($wildcards, static fn (string $wildcard): bool => str_ends_with($host, '.'.$wildcard));

            $domains[] = new SourceDomain(
                hostname: $host,
                generated: $generated,
                path: is_string($path) && $path !== '' && $path !== '/' ? $path : null,
                port: is_int($port) ? $port : null,
                composeService: $composeService,
            );
        }

        $hostnames = array_map(static fn (SourceDomain $domain): string => $domain->hostname, $domains);

        foreach ($domains as $domain) {
            $www = str_starts_with($domain->hostname, 'www.');

            if ($redirect === 'non-www' && $www) {
                $domain->redirectTo = substr($domain->hostname, 4);
            } elseif ($redirect === 'non-www' && ! $domain->generated) {
                $domain->www = true;
            } elseif ($redirect === 'www' && ! $www && in_array('www.'.$domain->hostname, $hostnames, true)) {
                $domain->redirectTo = 'www.'.$domain->hostname;
            }

            if ($domain->path !== null) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::PathRouting, "{$domain->hostname} serves only under {$domain->path} at Coolify.");
            }
        }

        return $domains;
    }

    /**
     * A Compose application's domains: `docker_compose_domains` keyed by the stack's service.
     *
     * @param  array<array-key, mixed>  $app
     * @return list<SourceDomain>
     */
    private function composeDomains(array $app): array
    {
        $raw = $app['docker_compose_domains'] ?? null;
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        $domains = [];
        $unsupported = [];

        foreach (is_array($decoded) ? $decoded : [] as $service => $entry) {
            if (is_string($service) && is_array($entry)) {
                array_push($domains, ...$this->domains(V::string($entry, 'domain'), null, $service, $unsupported));
            }
        }

        return $domains;
    }

    /**
     * Where an application's code lives. Coolify keeps a placeholder
     * repository (`coollabsio/coolify`) on apps that have none.
     *
     * @param  array<array-key, mixed>  $app
     */
    private function git(array $app): ?SourceGit
    {
        $repository = V::string($app, 'git_repository');
        $sourceType = (string) V::string($app, 'source_type');

        if ($repository === null || ($repository === 'coollabsio/coolify' && $sourceType === '' && V::string($app, 'private_key_id') === null)) {
            return null;
        }

        $root = trim((string) V::string($app, 'base_directory'), '/');
        $branch = V::string($app, 'git_branch');

        if (preg_match('~^(?:https?://|ssh://|git@)([^/:]+)[/:](.+?)(?:\.git)?/?$~i', $repository, $m) === 1) {
            $provider = match (strtolower($m[1])) {
                'github.com' => 'github',
                'gitlab.com' => 'gitlab',
                'bitbucket.org' => 'bitbucket',
                default => 'git',
            };

            return new SourceGit($provider, $provider === 'git' ? $repository : $m[2], $branch, $root);
        }

        $provider = match (true) {
            str_contains($sourceType, 'Gitlab') => 'gitlab',
            str_contains($sourceType, 'Gitea') => 'gitea',
            default => 'github',
        };

        return new SourceGit($provider, $repository, $branch, $root);
    }

    /**
     * @return list<SourceVolume>
     *
     * @throws SourceReaderFailed
     */
    private function storages(string $path): array
    {
        $answer = $this->api->optional($this->connection, $path);
        $answer = is_array($answer) ? $answer : [];
        $volumes = [];

        foreach (V::rows($answer, 'persistent_storages') as $row) {
            if (($mountPath = V::string($row, 'mount_path')) !== null) {
                $hostPath = V::string($row, 'host_path');
                $volumes[] = new SourceVolume($hostPath ?? V::string($row, 'name') ?? basename($mountPath), $mountPath, $hostPath === null ? SourceVolumeKind::Volume : SourceVolumeKind::Bind);
            }
        }

        foreach (V::rows($answer, 'file_storages') as $row) {
            if (($mountPath = V::string($row, 'mount_path')) !== null) {
                $volumes[] = V::bool($row, 'is_directory')
                    ? new SourceVolume(V::string($row, 'fs_path') ?? basename($mountPath), $mountPath, SourceVolumeKind::Bind)
                    : new SourceVolume(basename($mountPath), $mountPath, SourceVolumeKind::File, $this->values->seal(is_string($row['content'] ?? null) ? $row['content'] : ''));
            }
        }

        return $volumes;
    }

    /**
     * @return list<SourceSchedule>
     *
     * @throws SourceReaderFailed
     */
    private function tasks(string $path): array
    {
        $tasks = [];
        $answer = $this->api->optional($this->connection, $path);

        foreach (is_array($answer) ? array_filter($answer, is_array(...)) : [] as $row) {
            if (($command = V::string($row, 'command')) === null) {
                continue;
            }

            $tasks[] = new SourceSchedule(
                name: V::string($row, 'name') ?? 'task',
                command: $command,
                cron: V::string($row, 'frequency'),
                timeoutSeconds: V::int($row, 'timeout'),
                enabled: ($row['enabled'] ?? true) !== false,
                composeService: V::string($row, 'container'),
            );
        }

        return $tasks;
    }

    private function tick(DiscoveryPhase $phase): void
    {
        $this->progress->report($phase, ++$this->done, $this->total);
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws SourceReaderFailed
     */
    private function list(mixed $answer): array
    {
        if (! is_array($answer) || ! array_is_list($answer)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Coolify answered in a shape launchroom doesn’t know. Check that it runs Coolify v4.');
        }

        return array_values(array_filter($answer, is_array(...)));
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    private function object(mixed $answer): array
    {
        if (! is_array($answer) || ($answer !== [] && array_is_list($answer))) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Coolify answered in a shape launchroom doesn’t know. Check that it runs Coolify v4.');
        }

        return $answer;
    }
}
