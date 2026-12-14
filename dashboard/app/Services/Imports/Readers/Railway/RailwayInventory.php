<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Railway;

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
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Enums\VariableType;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\SealedValues;
use Carbon\CarbonImmutable;

/**
 * Turns a finished Railway discovery's state into the inventory. Databases
 * are services from Railway's templates, recognized by their image; their
 * logins and URLs come from their own variables. References stay
 * references: `${{Postgres.DATABASE_URL}}` names its target service and
 * the part it reads, `${{shared.KEY}}` a shared variable.
 *
 * Refs are Railway's ids: the service id in the production environment,
 * `<service id>@<environment id>` in the others.
 */
final readonly class RailwayInventory
{
    /** Image name patterns of Railway's database templates (and their upstream images). */
    private const array DATABASE_IMAGES = [
        '~(^|/)(postgres|postgres-ssl|postgis|pgvector|timescaledb(-ha)?)(:|@|$)~' => SourceDatabaseEngine::Postgres,
        '~(^|/)mysql(:|@|$)~' => SourceDatabaseEngine::MySql,
        '~(^|/)mariadb(:|@|$)~' => SourceDatabaseEngine::MariaDb,
        '~(^|/)mongo(db)?(:|@|$)~' => SourceDatabaseEngine::MongoDb,
        '~(^|/)redis(:|@|$)~' => SourceDatabaseEngine::Redis,
        '~(^|/)valkey(:|@|$)~' => SourceDatabaseEngine::Valkey,
        '~(^|/)clickhouse(-server)?(:|@|$)~' => SourceDatabaseEngine::ClickHouse,
        '~(^|/)getmeili/meilisearch(:|@|$)~' => SourceDatabaseEngine::Meilisearch,
    ];

    /**
     * The variables Railway's templates give each engine: login, password,
     * database, private and public URL (first found wins) and the scheme.
     */
    private const array LOGINS = [
        'postgres' => [['PGUSER', 'POSTGRES_USER'], ['PGPASSWORD', 'POSTGRES_PASSWORD'], ['PGDATABASE', 'POSTGRES_DB'], ['DATABASE_URL', 'DATABASE_PRIVATE_URL'], ['DATABASE_PUBLIC_URL'], 'postgresql'],
        'mysql' => [['MYSQLUSER', 'MYSQL_USER'], ['MYSQLPASSWORD', 'MYSQL_PASSWORD', 'MYSQL_ROOT_PASSWORD'], ['MYSQLDATABASE', 'MYSQL_DATABASE'], ['MYSQL_URL', 'DATABASE_URL'], ['MYSQL_PUBLIC_URL', 'DATABASE_PUBLIC_URL'], 'mysql'],
        'mariadb' => [['MARIADB_USER', 'MYSQLUSER', 'MYSQL_USER'], ['MARIADB_PASSWORD', 'MYSQLPASSWORD', 'MYSQL_PASSWORD', 'MARIADB_ROOT_PASSWORD'], ['MARIADB_DATABASE', 'MYSQLDATABASE', 'MYSQL_DATABASE'], ['MARIADB_PRIVATE_URL', 'MYSQL_URL', 'DATABASE_URL'], ['MARIADB_PUBLIC_URL', 'MYSQL_PUBLIC_URL', 'DATABASE_PUBLIC_URL'], 'mariadb'],
        'mongodb' => [['MONGOUSER', 'MONGO_INITDB_ROOT_USERNAME'], ['MONGOPASSWORD', 'MONGO_INITDB_ROOT_PASSWORD'], ['MONGO_INITDB_DATABASE'], ['MONGO_URL', 'DATABASE_URL'], ['MONGO_PUBLIC_URL', 'DATABASE_PUBLIC_URL'], 'mongodb'],
        'redis' => [['REDISUSER'], ['REDISPASSWORD', 'REDIS_PASSWORD'], [], ['REDIS_URL', 'REDIS_PRIVATE_URL'], ['REDIS_PUBLIC_URL'], 'redis'],
        'valkey' => [['VALKEY_USER', 'REDISUSER'], ['VALKEY_PASSWORD', 'REDISPASSWORD', 'REDIS_PASSWORD'], [], ['VALKEY_URL', 'REDIS_URL'], ['VALKEY_PUBLIC_URL', 'REDIS_PUBLIC_URL'], 'redis'],
        'clickhouse' => [['CLICKHOUSE_USER'], ['CLICKHOUSE_PASSWORD'], ['CLICKHOUSE_DB'], ['CLICKHOUSE_URL'], ['CLICKHOUSE_PUBLIC_URL'], 'clickhouse'],
        'meilisearch' => [[], ['MEILI_MASTER_KEY'], [], ['MEILI_PRIVATE_URL'], ['MEILI_PUBLIC_URL'], 'http'],
    ];

    private const string PLACEHOLDER = '/\$\{\{\s*([^{}]+?)\s*\}\}/';

    public function __construct(
        private SealedValues $values,
    ) {}

    /**
     * The `node`s of a Relay connection (`{edges: [{node}]}`).
     *
     * @return list<array<array-key, mixed>>
     */
    public static function nodes(mixed $connection): array
    {
        $nodes = [];

        foreach (is_array($connection) && is_array($connection['edges'] ?? null) ? $connection['edges'] : [] as $edge) {
            if (is_array($edge) && is_array($edge['node'] ?? null)) {
                $nodes[] = $edge['node'];
            }
        }

        return $nodes;
    }

    /**
     * @param  array<string, mixed>  $state  RailwayDiscovery::$state after run()
     * @param  list<string>  $warnings
     */
    public function build(array $state, array $warnings): SourceInventory
    {
        $account = is_array($state['account'] ?? null) ? $state['account'] : [];
        $structure = is_array($state['structure'] ?? null) ? $state['structure'] : [];
        $environments = is_array($state['environments'] ?? null) ? $state['environments'] : [];
        $projects = [];

        foreach (is_array($state['projects'] ?? null) ? $state['projects'] : [] as $listed) {
            $project = is_array($listed) && is_string($listed['id'] ?? null) ? $structure[$listed['id']] ?? null : null;

            if (is_array($project)) {
                $projects[] = $this->project($project, $environments, $warnings);
            }
        }

        return new SourceInventory(
            source: ImportSourceKind::Railway,
            account: is_string($account['name'] ?? null) ? $account['name'] : 'Railway',
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $projects,
            sourceHosts: ['.railway.internal', '.proxy.rlwy.net', '.up.railway.app', '.railway.app'],
            warnings: array_values(array_unique($warnings)),
        );
    }

    /**
     * @param  array<array-key, mixed>  $project
     * @param  array<array-key, mixed>  $environments
     * @param  list<string>  $warnings
     */
    private function project(array $project, array $environments, array &$warnings): SourceProject
    {
        $projectId = (string) V::string($project, 'id');
        $services = [];

        foreach (self::nodes($project['services'] ?? null) as $service) {
            if (is_string($service['id'] ?? null)) {
                $services[$service['id']] = $service;
            }
        }

        $all = array_values(array_filter(self::nodes($project['environments'] ?? null), static fn (array $environment): bool => is_string($environment['id'] ?? null)));
        $nodes = array_values(array_filter($all, static fn (array $environment): bool => ($environment['isEphemeral'] ?? false) !== true));
        $primary = V::string($project, 'primaryEnvironmentId')
            ?? V::string(array_find($nodes, static fn (array $environment): bool => strtolower((string) V::string($environment, 'name')) === 'production') ?? $nodes[0] ?? [], 'id');
        $result = [];

        foreach ($nodes as $environment) {
            $environmentId = (string) V::string($environment, 'id');
            $data = ['shared' => [], 'services' => []];

            foreach ($environments as $key => $chunk) {
                if (is_string($key) && str_starts_with($key, "{$projectId}|{$environmentId}|") && is_array($chunk)) {
                    $data['shared'] = is_array($chunk['shared'] ?? null) ? $chunk['shared'] : $data['shared'];
                    $data['services'] = [...$data['services'], ...(is_array($chunk['services'] ?? null) ? $chunk['services'] : [])];
                }
            }

            $result[] = $this->environment($environment, $environmentId === $primary, $services, $data, $warnings);
        }

        // Pull request environments are listed but not read: they become
        // preview settings, and their variables follow the base environment.
        foreach ($all as $environment) {
            if (($environment['isEphemeral'] ?? false) === true) {
                $result[] = new SourceEnvironment(ref: (string) V::string($environment, 'id'), name: V::string($environment, 'name') ?? 'pull request', ephemeral: true);
            }
        }

        return new SourceProject(ref: $projectId, name: V::string($project, 'name') ?? $projectId, environments: $result);
    }

    /**
     * @param  array<array-key, mixed>  $environment
     * @param  array<string, array<array-key, mixed>>  $services
     * @param  array{shared: array<array-key, mixed>, services: array<array-key, mixed>}  $data
     * @param  list<string>  $warnings
     */
    private function environment(array $environment, bool $production, array $services, array $data, array &$warnings): SourceEnvironment
    {
        $environmentId = (string) V::string($environment, 'id');
        $instances = [];
        $volumes = [];
        $refs = [];

        foreach (self::nodes($environment['serviceInstances'] ?? null) as $instance) {
            if (is_string($instance['serviceId'] ?? null)) {
                $instances[$instance['serviceId']] = $instance;
                $name = V::string($services[$instance['serviceId']] ?? [], 'name') ?? V::string($instance, 'serviceName') ?? $instance['serviceId'];
                $refs[$name] = $production ? $instance['serviceId'] : "{$instance['serviceId']}@{$environmentId}";
            }
        }

        foreach (self::nodes($environment['volumeInstances'] ?? null) as $volume) {
            if (is_string($volume['serviceId'] ?? null)) {
                $volumes[$volume['serviceId']][] = $volume;
            }
        }

        $engines = [];

        foreach ($instances as $serviceId => $instance) {
            $engines[$serviceId] = $this->engine(V::string(V::object($instance, 'source'), 'image'));
        }

        $sourceServices = [];
        $databases = [];

        foreach ($instances as $serviceId => $instance) {
            $service = $services[$serviceId] ?? [];
            $name = V::string($service, 'name') ?? V::string($instance, 'serviceName') ?? $serviceId;
            $ref = $refs[$name];
            $chunk = is_array($data['services'][$serviceId] ?? null) ? $data['services'][$serviceId] : [];
            $vars = is_array($chunk['vars'] ?? null) ? $chunk['vars'] : [];
            $tcp = is_array($chunk['tcp'] ?? null) ? array_values(array_filter($chunk['tcp'], is_array(...))) : [];
            $domains = is_array($chunk['domains'] ?? null) ? array_values(array_filter($chunk['domains'], is_array(...))) : [];
            $engine = $engines[$serviceId];

            if ($engine instanceof SourceDatabaseEngine) {
                $databases[] = $this->database($ref, $name, $engine, $instance, $vars, $tcp, $volumes[$serviceId] ?? []);

                continue;
            }

            $variables = $this->variables($vars, $name, $refs, $engines, $production, $environmentId, $warnings);
            $sourceServices[] = $this->service($ref, $name, $environmentId, $service, $instance, $variables, $vars, $domains, $tcp, $volumes[$serviceId] ?? []);
        }

        return new SourceEnvironment(
            ref: $environmentId,
            name: V::string($environment, 'name') ?? 'production',
            isProduction: $production,
            services: $sourceServices,
            databases: $databases,
            sharedVariables: $this->variables($data['shared'], 'shared variables', $refs, $engines, $production, $environmentId, $warnings),
        );
    }

    /**
     * @param  array<array-key, mixed>  $service
     * @param  array<array-key, mixed>  $instance
     * @param  list<SourceVariable>  $variables
     * @param  array<array-key, mixed>  $vars
     * @param  list<array<array-key, mixed>>  $domains
     * @param  list<array<array-key, mixed>>  $tcp
     * @param  list<array<array-key, mixed>>  $volumes
     */
    private function service(string $ref, string $name, string $environmentId, array $service, array $instance, array $variables, array $vars, array $domains, array $tcp, array $volumes): SourceService
    {
        $source = V::object($instance, 'source');
        $repo = V::string($source, 'repo');
        $image = V::string($source, 'image');
        $unsupported = [];

        $trigger = array_find(self::nodes($service['repoTriggers'] ?? null), static fn (array $trigger): bool => in_array(V::string($trigger, 'environmentId'), [$environmentId, null], true));
        $git = $repo === null ? null : new SourceGit('github', $repo, $trigger === null ? null : V::string($trigger, 'branch'), trim((string) V::string($instance, 'rootDirectory'), '/'));

        if ($repo === null && $image === null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::NoSource, 'Deployed from local files (railway up), with no repository or image to build from again.');
        }

        foreach ($tcp as $proxy) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'A TCP proxy on port '.(V::int($proxy, 'applicationPort') ?? '?').' isn’t imported; launchroom serves HTTP domains.');
        }

        $builder = strtoupper((string) V::string($instance, 'builder'));
        $preDeploy = $instance['preDeployCommand'] ?? null;
        $release = is_array($preDeploy) ? implode(' && ', array_filter($preDeploy, is_string(...))) : V::string($instance, 'preDeployCommand');
        $port = V::int(array_find($domains, static fn (array $domain): bool => V::int($domain, 'port') !== null) ?? [], 'port');
        $portValue = $this->values->reveal(self::ref($vars, 'PORT'));
        $schedule = V::string($instance, 'cronSchedule');

        return new SourceService(
            ref: $ref,
            name: $name,
            kind: match (true) {
                $schedule !== null => SourceServiceKind::Cron,
                $image !== null => SourceServiceKind::Image,
                $domains === [] => SourceServiceKind::Worker,
                default => SourceServiceKind::App,
            },
            git: $git,
            image: $image === null ? null : new SourceImage($image),
            build: $git instanceof SourceGit ? new SourceBuild(
                builder: match ($builder) {
                    'DOCKERFILE' => SourceBuilder::Dockerfile,
                    'NIXPACKS' => SourceBuilder::Nixpacks,
                    'HEROKU', 'PAKETO' => SourceBuilder::Buildpacks,
                    'RAILPACK' => SourceBuilder::Railpack,
                    default => SourceBuilder::Auto,
                },
                dockerfile: $builder === 'DOCKERFILE' ? V::string($instance, 'dockerfilePath') : null,
                buildCommand: V::string($instance, 'buildCommand'),
            ) : null,
            start: V::string($instance, 'startCommand'),
            release: $release === '' ? null : $release,
            port: $port ?? ($portValue !== null && ctype_digit($portValue) ? (int) $portValue : null),
            healthPath: V::string($instance, 'healthcheckPath'),
            replicas: V::int($instance, 'numReplicas'),
            schedule: $schedule,
            volumes: array_map(static fn (array $volume): SourceVolume => new SourceVolume(
                V::string(V::object($volume, 'volume'), 'name') ?? basename((string) V::string($volume, 'mountPath')),
                (string) V::string($volume, 'mountPath'),
                sizeBytes: ($size = V::int($volume, 'currentSizeMB')) === null ? null : $size * 1024 * 1024,
            ), array_values(array_filter($volumes, static fn (array $volume): bool => V::string($volume, 'mountPath') !== null))),
            domains: array_map(static fn (array $domain): SourceDomain => new SourceDomain(
                hostname: (string) V::string($domain, 'domain'),
                generated: ($domain['generated'] ?? false) === true || V::generated((string) V::string($domain, 'domain')),
                port: V::int($domain, 'port'),
            ), $domains),
            variables: $variables,
            hostnames: [$this->privateHost($vars, $name)],
            unsupported: $unsupported,
        );
    }

    /**
     * @param  array<array-key, mixed>  $instance
     * @param  array<array-key, mixed>  $vars
     * @param  list<array<array-key, mixed>>  $tcp
     * @param  list<array<array-key, mixed>>  $volumes
     */
    private function database(string $ref, string $name, SourceDatabaseEngine $engine, array $instance, array $vars, array $tcp, array $volumes): SourceDatabase
    {
        $image = V::string(V::object($instance, 'source'), 'image');
        [$userKeys, $passwordKeys, $databaseKeys, $privateKeys, $publicKeys, $scheme] = self::LOGINS[$engine->value] ?? self::LOGINS['postgres'];
        $refOf = static fn (array $keys): ?string => array_reduce($keys, static fn (?string $found, mixed $key): ?string => $found ?? (is_string($key) ? self::ref($vars, $key) : null));
        $value = fn (array $keys): ?string => array_reduce($keys, fn (?string $found, mixed $key): ?string => $found ?? (is_string($key) && ($v = $this->values->reveal(self::ref($vars, $key))) !== null && $v !== '' ? $v : null));

        $user = $value($userKeys) ?? ($engine->isCache() ? 'default' : null);
        $password = $refOf($passwordKeys);
        $database = $value($databaseKeys);
        $proxy = $tcp[0] ?? null;
        $public = $proxy !== null;

        $url = $public ? $refOf($publicKeys) : $refOf($privateKeys);

        if ($url === null && $public && ($proxyHost = V::string($proxy, 'domain')) !== null) {
            $url = $this->values->seal(V::url($scheme, $user, $this->values->reveal($password), $proxyHost, V::int($proxy, 'port'), $database));
        }

        $hostnames = [$this->privateHost($vars, $name)];

        if ($proxy !== null && ($proxyHost = V::string($proxy, 'domain')) !== null) {
            $hostnames[] = $proxyHost.':'.(V::int($proxy, 'port') ?? 0);
        }

        $size = array_sum(array_map(static fn (array $volume): int => V::int($volume, 'currentSizeMB') ?? 0, $volumes));

        return new SourceDatabase(
            ref: $ref,
            name: $name,
            engine: $engine,
            version: V::version($image),
            image: $image,
            flavour: $engine === SourceDatabaseEngine::Postgres ? V::flavour($image) : null,
            hostnames: $hostnames,
            databases: $database === null ? [] : [$database],
            users: $user === null ? [] : [new SourceDatabaseUser($user, $password)],
            access: new DataAccess(url: $url, public: $public && $url !== null, unlock: $public ? null : DataUnlock::RailwayPublicNetworking),
            sizeBytes: $size > 0 ? $size * 1024 * 1024 : null,
        );
    }

    /**
     * A service's variables with their references kept: each placeholder
     * names its target service (by name) and the part it reads. A
     * placeholder launchroom can't map (an unknown service, a Railway
     * variable without a launchroom counterpart) keeps the rendered value.
     *
     * @param  array<array-key, mixed>  $vars  key => [value ref, template ref]
     * @param  array<string, string>  $refs  service name => ref
     * @param  array<string, ?SourceDatabaseEngine>  $engines  service id => engine
     * @param  list<string>  $warnings
     * @return list<SourceVariable>
     */
    private function variables(array $vars, string $owner, array $refs, array $engines, bool $production, string $environmentId, array &$warnings): array
    {
        $list = [];
        $databaseRefs = [];

        foreach ($engines as $serviceId => $engine) {
            if ($engine instanceof SourceDatabaseEngine) {
                $databaseRefs[$production ? $serviceId : "{$serviceId}@{$environmentId}"] = true;
            }
        }

        foreach ($vars as $key => $pair) {
            $key = (string) $key;

            if (str_starts_with($key, 'RAILWAY_') || ! is_array($pair)) {
                continue;
            }

            $value = is_string($pair[0] ?? null) ? $pair[0] : null;
            $template = is_string($pair[1] ?? null) ? $pair[1] : null;
            $secret = VariableType::suggestFor($key) === VariableType::Secret;

            if ($value === null) {
                $list[] = new SourceVariable(key: $key, readable: false, secret: true);

                continue;
            }

            $text = (string) $this->values->reveal($template);
            $references = $template === null ? [] : $this->references($text, $refs, $databaseRefs);

            if ($references === null) {
                $warnings[] = "{$key} of {$owner} reads something launchroom can’t map, so it keeps the value Railway renders.";
            }

            $list[] = $references === null || $references === []
                ? new SourceVariable(key: $key, value: $value, secret: $secret)
                : new SourceVariable(key: $key, value: $value, secret: $secret, template: $template, references: $references);
        }

        return $list;
    }

    /**
     * The references of one template, or null when one can't be mapped.
     *
     * @param  array<string, string>  $refs
     * @param  array<string, true>  $databaseRefs
     * @return list<SourceVariableReference>|null
     */
    private function references(string $template, array $refs, array $databaseRefs): ?array
    {
        if (preg_match_all(self::PLACEHOLDER, $template, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $references = [];

        foreach ($matches as [$placeholder, $expression]) {
            $dot = strrpos($expression, '.');
            $scope = $dot === false ? null : trim(substr($expression, 0, $dot));
            $key = trim($dot === false ? $expression : substr($expression, $dot + 1));

            if ($scope === 'shared') {
                $references[] = new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Value, key: $key, shared: true);

                continue;
            }

            $target = $scope === null ? null : $refs[$scope] ?? null;

            if ($scope !== null && $target === null) {
                return null;
            }

            $part = RailwayReferences::part($key, $target !== null && isset($databaseRefs[$target]));

            if (! $part instanceof ReferencePart) {
                return null;
            }

            $references[] = new SourceVariableReference(placeholder: $placeholder, part: $part, key: $key, target: $target);
        }

        return $references;
    }

    /**
     * `<service>.railway.internal`: Railway renders it in RAILWAY_PRIVATE_DOMAIN,
     * else it is the service name in DNS form.
     *
     * @param  array<array-key, mixed>  $vars
     */
    private function privateHost(array $vars, string $name): string
    {
        $rendered = $this->values->reveal(self::ref($vars, 'RAILWAY_PRIVATE_DOMAIN'));

        return $rendered !== null && $rendered !== '' ? strtolower($rendered) : trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($name)), '-').'.railway.internal';
    }

    /**
     * The value ref of a variable read in a discovery step.
     *
     * @param  array<array-key, mixed>  $vars
     */
    private static function ref(array $vars, string $key): ?string
    {
        $pair = $vars[$key] ?? null;

        return is_array($pair) && is_string($pair[0] ?? null) ? $pair[0] : null;
    }

    private function engine(?string $image): ?SourceDatabaseEngine
    {
        if ($image === null) {
            return null;
        }

        foreach (self::DATABASE_IMAGES as $pattern => $engine) {
            if (preg_match($pattern, strtolower($image)) === 1) {
                return $engine;
            }
        }

        return null;
    }
}
