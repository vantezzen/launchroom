<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Dokploy;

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
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * One Dokploy discovery: reads project by project and translates the rows
 * into the inventory, sealing every value as it goes. Collects one warning
 * per thing it couldn't read.
 */
final class DokployDiscovery
{
    /** Database routers: engine, URL scheme, internal port (`<router>.one?<router>Id=`). */
    public const array DATABASES = [
        'postgres' => [SourceDatabaseEngine::Postgres, 'postgresql', 5432],
        'mysql' => [SourceDatabaseEngine::MySql, 'mysql', 3306],
        'mariadb' => [SourceDatabaseEngine::MariaDb, 'mariadb', 3306],
        'mongo' => [SourceDatabaseEngine::MongoDb, 'mongodb', 27017],
        'redis' => [SourceDatabaseEngine::Redis, 'redis', 6379],
    ];

    /** Newest backup files kept per database. */
    private const int BACKUP_FILES = 3;

    /** Dokploy's redirect presets (handle-redirect.tsx), with or without the escaped dot. */
    private const string TO_NON_WWW = '^https?://www.(.+)';

    private const string TO_WWW = '^https?://(?:www.)?(.+)';

    /** @var list<string> */
    public array $warnings = [];

    private int $done = 0;

    /**
     * @param  array<string, string>  $servers  serverId => address
     * @param  array<string, array<array-key, mixed>>  $destinations  destinationId => row
     */
    public function __construct(
        private readonly DokployApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
        private readonly string $panelHost,
        private readonly array $servers,
        private readonly array $destinations,
        private readonly int $total,
    ) {}

    /**
     * @throws SourceReaderFailed
     */
    public function project(string $id): SourceProject
    {
        $project = $this->object($this->api->query($this->connection, 'project.one', ['projectId' => $id]));
        $projectEnv = DokployVariables::parse(V::string($project, 'env'));
        $environments = [];

        foreach (V::rows($project, 'environments') as $environment) {
            $environmentEnv = DokployVariables::parse(V::string($environment, 'env'));

            foreach (array_keys(array_intersect_key($projectEnv, $environmentEnv)) as $key) {
                $this->warnings[] = "{$key} is set on the project and on the environment ".(V::string($environment, 'name') ?? '').' in Dokploy; launchroom keeps the environment’s value.';
            }

            $environments[] = $this->environment($environment, new DokployVariables($this->values, [...$projectEnv, ...$environmentEnv]));
        }

        $default = array_find($environments, static fn (SourceEnvironment $environment): bool => $environment->isProduction);

        if ($default === null && $environments !== []) {
            $environments[0]->isProduction = true;
        }

        return new SourceProject(ref: $id, name: V::string($project, 'name') ?? $id, environments: $environments);
    }

    /**
     * @param  array<array-key, mixed>  $environment
     *
     * @throws SourceReaderFailed
     */
    private function environment(array $environment, DokployVariables $variables): SourceEnvironment
    {
        $services = [];
        $databases = [];

        foreach (V::rows($environment, 'applications') as $row) {
            if (($id = V::string($row, 'applicationId')) !== null) {
                $services[] = $this->application($id, $variables);
            }
        }

        foreach (V::rows($environment, 'compose') as $row) {
            if (($id = V::string($row, 'composeId')) !== null) {
                $services[] = $this->compose($id, $variables);
            }
        }

        foreach (self::DATABASES as $router => [$engine, $scheme, $port]) {
            foreach (V::rows($environment, $router) as $row) {
                if (($id = V::string($row, $router.'Id')) !== null) {
                    $databases[] = $this->database($router, $id, $engine, $scheme, $port);
                }
            }
        }

        foreach (V::rows($environment, 'libsql') as $row) {
            if (($id = V::string($row, 'libsqlId')) !== null) {
                $databases[] = new SourceDatabase(ref: $id, name: V::string($row, 'name') ?? $id, engine: SourceDatabaseEngine::LibSql, hostnames: array_filter([V::string($row, 'appName')]));
                $this->tick(DiscoveryPhase::Databases);
            }
        }

        return new SourceEnvironment(
            ref: V::string($environment, 'environmentId') ?? '',
            name: V::string($environment, 'name') ?? 'production',
            isProduction: V::bool($environment, 'isDefault'),
            services: $services,
            databases: $databases,
            sharedVariables: $variables->shared(),
        );
    }

    /**
     * @throws SourceReaderFailed
     */
    private function application(string $id, DokployVariables $variables): SourceService
    {
        $app = $this->object($this->api->query($this->connection, 'application.one', ['applicationId' => $id]));
        $name = V::string($app, 'name') ?? $id;
        $source = V::string($app, 'sourceType') ?? 'github';
        $unsupported = [];

        $git = $this->git($app, $source);
        $image = $source === 'docker' && ($reference = V::string($app, 'dockerImage')) !== null
            ? new SourceImage($reference, private: V::string($app, 'registryId') !== null || V::string($app, 'username') !== null)
            : null;

        if ($source === 'drop') {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::NoSource, 'Deployed from an uploaded archive, so there is no repository to build from again.');
        }

        $buildType = V::string($app, 'buildType') ?? 'nixpacks';
        $build = $git instanceof SourceGit ? new SourceBuild(
            builder: match ($buildType) {
                'dockerfile' => SourceBuilder::Dockerfile,
                'railpack' => SourceBuilder::Railpack,
                'static' => SourceBuilder::StaticFiles,
                'heroku_buildpacks', 'paketo_buildpacks' => SourceBuilder::Buildpacks,
                default => SourceBuilder::Nixpacks,
            },
            dockerfile: $buildType === 'dockerfile' ? V::string($app, 'dockerfile') : null,
            target: $buildType === 'dockerfile' ? V::string($app, 'dockerBuildStage') : null,
        ) : null;

        $env = $variables->service(V::string($app, 'env'), $name, $this->warnings);
        $env = $this->buildVariables($env, V::string($app, 'buildArgs'), $variables, $name, false);
        $env = $this->buildVariables($env, V::string($app, 'buildSecrets'), $variables, $name, true);

        foreach (V::rows($app, 'security') as $_) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::BasicAuth, 'Password protection (basic auth) isn’t imported.');

            break;
        }

        foreach (V::rows($app, 'ports') as $port) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Publishes container port '.(V::int($port, 'targetPort') ?? '?').' on the server’s port '.(V::int($port, 'publishedPort') ?? '?').'.');
        }

        $domains = $this->domains(V::rows($app, 'domains'), $unsupported);
        $domains = $this->redirects($domains, V::rows($app, 'redirects'), $unsupported);
        $port = array_find(V::rows($app, 'domains'), static fn (array $domain): bool => V::int($domain, 'port') !== null);

        if (V::bool($app, 'isPreviewDeploymentsActive')) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Preview deployments are set up again in launchroom’s preview settings.');
        }

        $this->tick(DiscoveryPhase::Services);

        return new SourceService(
            ref: $id,
            name: $name,
            kind: match (true) {
                $image instanceof SourceImage => SourceServiceKind::Image,
                $buildType === 'static' => SourceServiceKind::StaticSite,
                default => SourceServiceKind::App,
            },
            git: $git,
            image: $image,
            build: $build,
            start: V::command(V::string($app, 'command'), V::object($app, 'args')),
            port: $port === null ? null : V::int($port, 'port'),
            replicas: V::int($app, 'replicas'),
            tasks: $this->schedules($id, 'application'),
            volumes: $this->mounts(V::rows($app, 'mounts')),
            domains: $domains,
            variables: $env,
            hostnames: array_filter([V::string($app, 'appName')]),
            unsupported: $unsupported,
        );
    }

    /**
     * @throws SourceReaderFailed
     */
    private function compose(string $id, DokployVariables $variables): SourceService
    {
        $compose = $this->object($this->api->query($this->connection, 'compose.one', ['composeId' => $id]));
        $name = V::string($compose, 'name') ?? $id;
        $source = V::string($compose, 'sourceType') ?? 'raw';
        $file = V::string($compose, 'composeFile');
        $path = V::string($compose, 'composePath');
        $unsupported = [];

        if ($file === null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'The Compose file lives in the repository'.($path === null ? '' : " at {$path}").' and Dokploy doesn’t hand it out.');
        }

        if (V::string($compose, 'composeType') === 'stack') {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'Deployed as a Docker Swarm stack: deploy settings in the file are not imported.');
        }

        if (V::string($compose, 'command') !== null) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, 'A custom Compose command isn’t imported.');
        }

        $domains = $this->domains(V::rows($compose, 'domains'), $unsupported);
        $this->tick(DiscoveryPhase::Services);

        return new SourceService(
            ref: $id,
            name: $name,
            kind: SourceServiceKind::Compose,
            git: $source === 'raw' ? null : $this->git($compose, $source),
            compose: $file === null ? null : new SourceCompose($this->values->seal($file), $path),
            tasks: $this->schedules($id, 'compose'),
            volumes: $this->mounts(V::rows($compose, 'mounts')),
            domains: $domains,
            variables: $variables->service(V::string($compose, 'env'), $name, $this->warnings),
            hostnames: array_filter([V::string($compose, 'appName')]),
            unsupported: $unsupported,
        );
    }

    /**
     * @throws SourceReaderFailed
     */
    private function database(string $router, string $id, SourceDatabaseEngine $engine, string $scheme, int $port): SourceDatabase
    {
        $row = $this->object($this->api->query($this->connection, $router.'.one', [$router.'Id' => $id]));
        $name = V::string($row, 'name') ?? $id;
        $appName = V::string($row, 'appName') ?? $id;
        $image = V::string($row, 'dockerImage');
        $database = $router === 'redis' || $router === 'mongo' ? null : V::string($row, 'databaseName');
        $user = $router === 'redis' ? 'default' : V::string($row, 'databaseUser');
        $password = V::string($row, 'databasePassword');
        $rootPassword = V::string($row, 'databaseRootPassword');

        $users = [];

        if ($rootPassword !== null) {
            $users[] = new SourceDatabaseUser('root', $this->values->seal($rootPassword));
        }

        if ($user !== null) {
            $users[] = new SourceDatabaseUser($user, $password === null ? null : $this->values->seal($password));
        }

        // MySQL and MariaDB dump every logical database with root (another
        // database on the same server isn't granted to the app user).
        [$loginUser, $loginPassword] = $rootPassword !== null ? ['root', $rootPassword] : [$user, $password];
        $query = $router === 'mongo' ? 'authSource=admin&directConnection=true' : '';
        $externalPort = V::int($row, 'externalPort');
        $publicHost = ($serverId = V::string($row, 'serverId')) !== null ? $this->servers[$serverId] ?? null : $this->panelHost;
        $public = $externalPort !== null && $publicHost !== null && $publicHost !== '';

        $url = $public
            ? V::url($scheme, $loginUser, $loginPassword, $publicHost, $externalPort, $database, $query)
            : V::url($scheme, $loginUser, $loginPassword, $appName, $port, $database, $query);

        $this->tick(DiscoveryPhase::Databases);

        return new SourceDatabase(
            ref: $id,
            name: $name,
            engine: $engine,
            version: V::version($image),
            image: $image,
            flavour: $engine === SourceDatabaseEngine::Postgres ? V::flavour($image) : null,
            hostnames: array_values(array_filter([$appName, $public ? "{$publicHost}:{$externalPort}" : null])),
            databases: $database === null ? [] : [$database],
            users: $users,
            access: new DataAccess(
                url: $this->values->seal($url),
                public: $public,
                unlock: $public ? null : DataUnlock::DokployExternalPort,
                backups: $this->backups($row, $appName),
            ),
            unsupported: $router === 'mongo' && V::bool($row, 'replicaSets') ? [new SourceUnsupported(UnsupportedFeature::Other, 'Runs as a replica set; launchroom runs one MongoDB server.')] : [],
        );
    }

    /**
     * The newest dumps of a database's backups in their S3 destination.
     *
     * @param  array<array-key, mixed>  $row
     * @return list<SourceBackupFile>
     *
     * @throws SourceReaderFailed
     */
    private function backups(array $row, string $appName): array
    {
        $files = [];

        foreach (V::rows($row, 'backups') as $backup) {
            $destination = $this->destinations[V::string($backup, 'destinationId') ?? ''] ?? null;

            if ($destination === null || V::string($backup, 'backupType') === 'compose') {
                continue;
            }

            if (V::bool($destination, 'encryptionEnabled')) {
                $this->warnings[] = "The backups of {$appName} are encrypted in Dokploy, so launchroom copies the data from the database instead.";

                continue;
            }

            $endpoint = V::string($destination, 'endpoint');
            $bucket = V::string($destination, 'bucket');
            $accessKey = V::string($destination, 'accessKey');
            $secretKey = V::string($destination, 'secretAccessKey');

            if ($endpoint === null || $bucket === null || $accessKey === null || $secretKey === null) {
                continue;
            }

            $this->progress->report(DiscoveryPhase::Backups, $this->done, $this->total);
            $prefix = trim(V::string($backup, 'prefix') ?? '', '/');
            $input = ['destinationId' => (string) V::string($backup, 'destinationId'), 'search' => ($prefix === '' ? '' : $prefix.'/').$appName.'/'];

            if (($serverId = V::string($row, 'serverId')) !== null) {
                $input['serverId'] = $serverId;
            }

            $listed = $this->api->optional($this->connection, 'backup.listBackupFiles', $input);
            $objects = is_array($listed) ? array_values(array_filter($listed, static fn (mixed $file): bool => is_array($file) && ! V::bool($file, 'IsDir') && V::string($file, 'Path') !== null)) : [];
            usort($objects, static fn (array $a, array $b): int => strcmp((string) V::string($b, 'Name'), (string) V::string($a, 'Name')));

            if ($objects === []) {
                continue;
            }

            $storage = new SourceBackupStorage(
                endpoint: str_contains($endpoint, '://') ? $endpoint : 'https://'.$endpoint,
                bucket: $bucket,
                accessKey: $this->values->seal($accessKey),
                secretKey: $this->values->seal($secretKey),
                region: V::string($destination, 'region'),
                pathStyle: strtolower((string) V::string($destination, 'provider')) !== 'aws',
            );

            foreach (array_slice($objects, 0, self::BACKUP_FILES) as $object) {
                $files[] = new SourceBackupFile(
                    objectKey: (string) V::string($object, 'Path'),
                    storage: $storage,
                    sizeBytes: V::int($object, 'Size'),
                    takenAt: $this->takenAt($object),
                    database: V::string($backup, 'database'),
                );
            }
        }

        usort($files, static fn (SourceBackupFile $a, SourceBackupFile $b): int => strcmp((string) $b->takenAt, (string) $a->takenAt));

        return $files;
    }

    /**
     * When a dump was written: rclone's ModTime when it has one, else the
     * timestamp in Dokploy's file name (`…-2026-12-05T13-47-01-348Z.sql.gz`).
     *
     * @param  array<array-key, mixed>  $object
     */
    private function takenAt(array $object): ?string
    {
        $modified = V::string($object, 'ModTime');

        if ($modified !== null && strtotime($modified) !== false) {
            return gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($modified));
        }

        return preg_match('/(\d{4}-\d{2}-\d{2})T(\d{2})-(\d{2})-(\d{2})(?:-\d{1,3})?Z/', (string) V::string($object, 'Name'), $m) === 1
            ? "{$m[1]}T{$m[2]}:{$m[3]}:{$m[4]}Z"
            : null;
    }

    /**
     * Where an app or stack's code lives.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function git(array $row, string $source): ?SourceGit
    {
        [$provider, $repository, $branch, $path] = match ($source) {
            'github' => ['github', $this->slug(V::string($row, 'owner'), V::string($row, 'repository')), V::string($row, 'branch'), V::string($row, 'buildPath')],
            'gitlab' => ['gitlab', V::string($row, 'gitlabPathNamespace') ?? $this->slug(V::string($row, 'gitlabOwner'), V::string($row, 'gitlabRepository')), V::string($row, 'gitlabBranch'), V::string($row, 'gitlabBuildPath')],
            'gitea' => ['gitea', $this->slug(V::string($row, 'giteaOwner'), V::string($row, 'giteaRepository')), V::string($row, 'giteaBranch'), V::string($row, 'giteaBuildPath')],
            'bitbucket' => ['bitbucket', $this->slug(V::string($row, 'bitbucketOwner'), V::string($row, 'bitbucketRepositorySlug') ?? V::string($row, 'bitbucketRepository')), V::string($row, 'bitbucketBranch'), V::string($row, 'bitbucketBuildPath')],
            'git' => ['git', V::string($row, 'customGitUrl'), V::string($row, 'customGitBranch'), V::string($row, 'customGitBuildPath')],
            default => [null, null, null, null],
        };

        if ($provider === null || $repository === null) {
            return null;
        }

        return new SourceGit($provider, $repository, $branch, trim((string) $path, '/'));
    }

    private function slug(?string $owner, ?string $repository): ?string
    {
        return $owner === null || $repository === null ? null : "{$owner}/{$repository}";
    }

    /**
     * Build arguments and secrets become variables when the service doesn't
     * set the same key already (launchroom passes variables to the build).
     *
     * @param  list<SourceVariable>  $env
     * @return list<SourceVariable>
     */
    private function buildVariables(array $env, ?string $text, DokployVariables $variables, string $name, bool $secret): array
    {
        $keys = array_map(static fn (SourceVariable $variable): string => $variable->key, $env);

        foreach ($variables->service($text, $name, $this->warnings, $secret) as $variable) {
            if (! in_array($variable->key, $keys, true)) {
                $env[] = $variable;
            }
        }

        return $env;
    }

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceDomain>
     */
    private function domains(array $rows, array &$unsupported): array
    {
        $domains = [];

        foreach ($rows as $row) {
            $host = V::string($row, 'host');

            if ($host === null || ($row['enabled'] ?? true) === false || V::string($row, 'previewDeploymentId') !== null || V::string($row, 'domainType') === 'preview') {
                continue;
            }

            $host = strtolower($host);
            $path = V::string($row, 'path');

            if (V::string($row, 'certificateType') === 'custom') {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::CustomCertificate, "{$host} uses its own certificate; launchroom issues one with Let’s Encrypt.");
            }

            if (V::object($row, 'middlewares') !== [] || V::bool($row, 'forwardAuthEnabled')) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::Middleware, "Proxy middlewares on {$host} aren’t imported.");
            }

            if (V::bool($row, 'stripPath') || (V::string($row, 'internalPath') ?? '/') !== '/') {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::PathRouting, "Path rewriting on {$host} isn’t imported.");
            }

            $domains[] = new SourceDomain(
                hostname: $host,
                generated: V::generated($host),
                path: $path === null || $path === '/' ? null : $path,
                port: V::int($row, 'port'),
                composeService: V::string($row, 'serviceName'),
            );
        }

        return $domains;
    }

    /**
     * Dokploy's two www presets become launchroom's www redirect; any other
     * redirect rule is reported.
     *
     * @param  list<SourceDomain>  $domains
     * @param  list<array<array-key, mixed>>  $redirects
     * @param  list<SourceUnsupported>  $unsupported
     * @return list<SourceDomain>
     */
    private function redirects(array $domains, array $redirects, array &$unsupported): array
    {
        foreach ($redirects as $redirect) {
            $regex = str_replace('\\.', '.', (string) V::string($redirect, 'regex'));
            $replacement = (string) V::string($redirect, 'replacement');

            if ($regex === self::TO_NON_WWW && $replacement === 'https://${1}') {
                foreach ($domains as $domain) {
                    if (str_starts_with($domain->hostname, 'www.')) {
                        $domain->redirectTo = substr($domain->hostname, 4);
                    } else {
                        $domain->www = ! $domain->generated;
                    }
                }
            } elseif ($regex === self::TO_WWW && $replacement === 'https://www.${1}') {
                $hostnames = array_map(static fn (SourceDomain $domain): string => $domain->hostname, $domains);

                foreach ($domains as $domain) {
                    if (! str_starts_with($domain->hostname, 'www.') && in_array('www.'.$domain->hostname, $hostnames, true)) {
                        $domain->redirectTo = 'www.'.$domain->hostname;
                    }
                }
            } else {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::Middleware, 'A custom redirect rule isn’t imported.');
            }
        }

        return $domains;
    }

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return list<SourceVolume>
     */
    private function mounts(array $rows): array
    {
        $volumes = [];

        foreach ($rows as $row) {
            $mountPath = V::string($row, 'mountPath');

            if ($mountPath === null) {
                continue;
            }

            $volumes[] = match (V::string($row, 'type')) {
                'bind' => new SourceVolume(V::string($row, 'hostPath') ?? $mountPath, $mountPath, SourceVolumeKind::Bind),
                'file' => new SourceVolume(V::string($row, 'filePath') ?? basename($mountPath), $mountPath, SourceVolumeKind::File, $this->values->seal(is_string($row['content'] ?? null) ? $row['content'] : '')),
                default => new SourceVolume(V::string($row, 'volumeName') ?? basename($mountPath), $mountPath),
            };
        }

        return $volumes;
    }

    /**
     * @return list<SourceSchedule>
     *
     * @throws SourceReaderFailed
     */
    private function schedules(string $id, string $type): array
    {
        $tasks = [];
        $listed = $this->api->optional($this->connection, 'schedule.list', ['id' => $id, 'scheduleType' => $type]);

        foreach (is_array($listed) ? array_filter($listed, is_array(...)) : [] as $row) {
            $command = V::string($row, 'command');

            if ($command === null) {
                continue;
            }

            $tasks[] = new SourceSchedule(
                name: V::string($row, 'name') ?? 'schedule',
                command: $command,
                cron: V::string($row, 'cronExpression'),
                timeZone: V::string($row, 'timezone') ?? 'UTC',
                shell: V::string($row, 'shellType') === 'bash' ? 'bash' : 'sh',
                enabled: ($row['enabled'] ?? true) !== false,
                composeService: V::string($row, 'serviceName'),
            );
        }

        return $tasks;
    }

    private function tick(DiscoveryPhase $phase): void
    {
        $this->progress->report($phase, ++$this->done, $this->total);
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws SourceReaderFailed
     */
    private function object(mixed $answer): array
    {
        if (! is_array($answer) || array_is_list($answer)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Dokploy answered in a shape launchroom doesn’t know. Check that it runs a current version.');
        }

        return $answer;
    }
}
