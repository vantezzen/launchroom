<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Heroku;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Enums\VariableType;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\ConnectionString;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * One reading of a Heroku account (docs/25 §2.2): its apps (a team's when
 * `SourceConnection::$scope` names one), pipelines and their stages, and
 * per app the formation, buildpacks, config vars, add-ons and their
 * attachments, domains and newest build. Values are sealed as they are
 * read.
 *
 * A pipeline is a project: production apps are production, staging and
 * development apps are lasting environments, review apps are a pull
 * request's environment (their apps aren't read). An app outside a
 * pipeline is a project of its own. Each process type of an app is a
 * service: `web` the app, the rest workers; `release` is the app's
 * release command.
 */
final class HerokuDiscovery
{
    /** Official language buildpacks launchroom's detection (Railpack) builds the same languages for. */
    private const array LANGUAGES = ['nodejs', 'python', 'ruby', 'go', 'php', 'java', 'gradle', 'scala', 'clojure', 'jvm', 'dotnet'];

    private const array STAGES = ['production' => 0, 'staging' => 1, 'development' => 2];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $sourceHosts = ['.herokuapp.com', '.herokudns.com'];

    private int $done = 0;

    private int $total = 0;

    public function __construct(
        private readonly HerokuApi $api,
        private readonly SourceConnection $connection,
        private readonly SealedValues $values,
        private readonly DiscoveryProgress $progress,
        private readonly string $account = 'Heroku',
    ) {}

    /**
     * @throws SourceReaderFailed
     */
    public function run(): SourceInventory
    {
        $this->progress->report(DiscoveryPhase::Projects, 0);
        $scope = $this->connection->scope;
        $apps = [];

        foreach ($this->api->list($this->connection, $scope === null ? '/apps' : '/teams/'.rawurlencode($scope).'/apps') as $app) {
            $id = V::string($app, 'id');

            if ($id !== null && V::string($app, 'name') !== null) {
                $apps[$id] = $app;
            }
        }

        $pipelines = [];

        foreach ($this->api->list($this->connection, '/pipelines', optional: true) as $pipeline) {
            if (($id = V::string($pipeline, 'id')) !== null) {
                $pipelines[$id] = $pipeline;
            }
        }

        /** @var array<string, array{pipeline: string, stage: string}> $couplings app id => coupling */
        $couplings = [];

        foreach ($pipelines === [] ? [] : $this->api->list($this->connection, '/pipeline-couplings', optional: true) as $coupling) {
            $app = V::string(V::object($coupling, 'app'), 'id');
            $pipeline = V::string(V::object($coupling, 'pipeline'), 'id');

            if ($app !== null && $pipeline !== null && isset($apps[$app], $pipelines[$pipeline])) {
                $couplings[$app] = ['pipeline' => $pipeline, 'stage' => V::string($coupling, 'stage') ?? 'production'];
            }
        }

        // Review apps: their apps aren't read, the pipeline gets a pull request's environment.
        $review = [];
        $reviewVariables = [];
        $used = array_unique(array_column($couplings, 'pipeline'));
        $this->total = count($used) * 2 + count($apps) * 7;

        foreach ($used as $pipeline) {
            $config = $this->api->object($this->connection, "/pipelines/{$pipeline}/review-app-config", optional: true);
            $rows = $this->api->list($this->connection, "/pipelines/{$pipeline}/review-apps", optional: true);
            $this->tick(DiscoveryPhase::Projects, 2);

            foreach ($rows as $row) {
                if (($app = V::string(V::object($row, 'app'), 'id')) !== null) {
                    unset($apps[$app], $couplings[$app]);
                }
            }

            if (($config !== null && V::bool($config, 'enabled')) || $rows !== [] || in_array('review', array_column(array_filter($couplings, static fn (array $c): bool => $c['pipeline'] === $pipeline), 'stage'), true)) {
                $review[$pipeline] = true;
                $reviewVariables[$pipeline] = $this->api->object($this->connection, "/pipelines/{$pipeline}/stage/review/config-vars", optional: true) ?? [];
            }
        }

        // Apps coupled as review apps (the older way) are pull requests' apps too.
        foreach ($couplings as $app => $coupling) {
            if ($coupling['stage'] === 'review' || $coupling['stage'] === 'test') {
                unset($apps[$app], $couplings[$app]);
            }
        }

        $read = [];

        foreach ($apps as $id => $app) {
            $read[$id] = $this->app($app);
        }

        $databases = $this->databases($read);

        return new SourceInventory(
            source: ImportSourceKind::Heroku,
            account: $this->account,
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $this->projects($pipelines, $couplings, $read, $databases, $review, $reviewVariables),
            sourceHosts: array_values(array_unique($this->sourceHosts)),
            warnings: $this->warnings,
        );
    }

    /**
     * Everything launchroom reads of one app.
     *
     * @param  array<array-key, mixed>  $app
     * @return array{app: array<array-key, mixed>, formation: list<array<array-key, mixed>>, buildpacks: list<string>, vars: array<string, string>, addons: list<array<array-key, mixed>>, attachments: list<array<array-key, mixed>>, domains: list<array<array-key, mixed>>, repository: ?string}
     *
     * @throws SourceReaderFailed
     */
    private function app(array $app): array
    {
        $id = (string) V::string($app, 'id');
        $this->tick(DiscoveryPhase::Services);
        $formation = $this->api->list($this->connection, "/apps/{$id}/formation");
        $buildpacks = array_values(array_filter(array_map(static fn (array $row): ?string => V::string(V::object($row, 'buildpack'), 'name') ?? V::string(V::object($row, 'buildpack'), 'url'), $this->sorted($this->api->list($this->connection, "/apps/{$id}/buildpack-installations"))), is_string(...)));
        $this->tick(DiscoveryPhase::Services, 2);

        $vars = [];
        $config = $this->api->object($this->connection, "/apps/{$id}/config-vars") ?? [];

        foreach ($config as $key => $value) {
            if (is_string($value) || is_int($value)) {
                $vars[(string) $key] = $this->values->seal((string) $value);
            }
        }

        $this->tick(DiscoveryPhase::Variables);
        $addons = $this->api->list($this->connection, "/apps/{$id}/addons");
        $attachments = $this->api->list($this->connection, "/apps/{$id}/addon-attachments");
        $this->tick(DiscoveryPhase::Databases, 2);
        $domains = $this->api->list($this->connection, "/apps/{$id}/domains");
        $this->tick(DiscoveryPhase::Domains);
        $builds = $this->api->list($this->connection, "/apps/{$id}/builds", optional: true, range: 'id ..; max=200', pages: 1);
        $this->tick(DiscoveryPhase::Services);

        return [
            'app' => $app,
            'formation' => $formation,
            'buildpacks' => $buildpacks,
            'vars' => $vars,
            'addons' => $addons,
            'attachments' => $attachments,
            'domains' => $domains,
            'repository' => $this->repository($builds),
        ];
    }

    /**
     * `owner/name` of the GitHub repository the newest successful build
     * came from, when its source archive is GitHub's (the GitHub
     * integration builds from `api.github.com/repos/<owner>/<name>/tarball/<sha>`).
     *
     * @param  list<array<array-key, mixed>>  $builds
     */
    private function repository(array $builds): ?string
    {
        $succeeded = array_values(array_filter($builds, static fn (array $build): bool => V::string($build, 'status') === 'succeeded'));
        usort($succeeded, static fn (array $a, array $b): int => strcmp((string) V::string($b, 'created_at'), (string) V::string($a, 'created_at')));
        $url = $succeeded === [] ? null : V::string(V::object($succeeded[0], 'source_blob'), 'url');

        if ($url === null) {
            return null;
        }

        foreach (['#^https://api\.github\.com/repos/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)/(?:tarball|zipball)(?:/|$)#', '#^https://codeload\.github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)/#', '#^https://github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)/(?:archive|tarball)/#'] as $pattern) {
            if (preg_match($pattern, $url, $m) === 1) {
                return $m[1].'/'.preg_replace('/\.git$/', '', $m[2]);
            }
        }

        return null;
    }

    /**
     * Heroku Postgres and Heroku Key-Value Store add-ons of the apps read,
     * once each (an add-on attached to several apps is one database), by
     * add-on id, with the app that owns it.
     *
     * @param  array<string, array{app: array<array-key, mixed>, formation: list<array<array-key, mixed>>, buildpacks: list<string>, vars: array<string, string>, addons: list<array<array-key, mixed>>, attachments: list<array<array-key, mixed>>, domains: list<array<array-key, mixed>>, repository: ?string}>  $read
     * @return array<string, array{database: SourceDatabase, owner: string, vars: list<string>}> add-on id => database, the app it belongs to, its config var keys
     */
    private function databases(array $read): array
    {
        $databases = [];

        foreach ($read as $appId => $data) {
            foreach ($data['addons'] as $addon) {
                $id = V::string($addon, 'id');
                $service = V::string(V::object($addon, 'addon_service'), 'name');
                $engine = match ($service) {
                    'heroku-postgresql' => SourceDatabaseEngine::Postgres,
                    'heroku-redis' => SourceDatabaseEngine::Redis,
                    default => null,
                };

                if ($id === null || ! $engine instanceof SourceDatabaseEngine || isset($databases[$id])) {
                    continue;
                }

                $owner = V::string(V::object($addon, 'app'), 'id') ?? $appId;
                $owner = isset($read[$owner]) ? $owner : $appId;
                $keys = array_values(array_filter(is_array($addon['config_vars'] ?? null) ? $addon['config_vars'] : [], is_string(...)));
                $databases[$id] = ['database' => $this->database($id, $addon, $engine, $read[$owner], $keys), 'owner' => $owner, 'vars' => $keys];
            }
        }

        return $databases;
    }

    /**
     * @param  array<array-key, mixed>  $addon
     * @param  array{app: array<array-key, mixed>, formation: list<array<array-key, mixed>>, buildpacks: list<string>, vars: array<string, string>, addons: list<array<array-key, mixed>>, attachments: list<array<array-key, mixed>>, domains: list<array<array-key, mixed>>, repository: ?string}  $owner
     * @param  list<string>  $keys
     */
    private function database(string $id, array $addon, SourceDatabaseEngine $engine, array $owner, array $keys): SourceDatabase
    {
        $name = V::string($addon, 'name') ?? $id;
        $urlRef = null;

        foreach ([...$keys, ...$this->attachmentKeys($owner['attachments'], $id)] as $key) {
            if (isset($owner['vars'][$key])) {
                $urlRef = $owner['vars'][$key];

                break;
            }
        }

        $parsed = $urlRef === null ? null : ConnectionString::parse((string) $this->values->reveal($urlRef));
        $hostnames = $parsed instanceof ConnectionString ? array_values(array_unique([$parsed->host, $parsed->host.':'.($parsed->port ?? ($engine === SourceDatabaseEngine::Postgres ? 5432 : 6379))])) : [];

        if ($parsed instanceof ConnectionString) {
            $this->sourceHosts[] = $parsed->host;
        }

        // Common Runtime databases accept connections from the internet (with TLS); Private Space and Shield ones don't.
        $private = V::object($owner['app'], 'space') !== [];
        $plan = V::string(V::object($addon, 'plan'), 'name');

        if ($urlRef === null) {
            $this->warnings[] = "{$name}: Heroku didn’t hand out its connection URL, so its data can’t be copied from there.";
        }

        return new SourceDatabase(
            ref: $id,
            name: $name,
            engine: $engine,
            hostnames: $hostnames,
            databases: $parsed?->database() === null ? [] : [$parsed->database()],
            users: $parsed?->user === null ? [] : [new SourceDatabaseUser($parsed->user, $parsed->password === null ? null : $this->values->seal($parsed->password))],
            access: new DataAccess(
                url: $urlRef,
                public: $urlRef !== null && ! $private,
                unlock: $engine === SourceDatabaseEngine::Postgres && ($private || $urlRef === null) ? DataUnlock::HerokuPgBackups : null,
            ),
            unsupported: $plan !== null && preg_match('/:(private|shield)-/', $plan) === 1 ? [new SourceUnsupported(UnsupportedFeature::Other, "{$plan} runs in a Private Space: copy it from a backup.")] : [],
        );
    }

    /**
     * Config var keys an app's attachments of one add-on set (`DATABASE`
     * → `DATABASE_URL`, `REDIS` → `REDIS_URL` and `REDIS_TLS_URL`).
     *
     * @param  list<array<array-key, mixed>>  $attachments
     * @return list<string>
     */
    private function attachmentKeys(array $attachments, string $addon): array
    {
        $keys = [];

        foreach ($attachments as $attachment) {
            $name = V::string($attachment, 'name');

            if ($name !== null && V::string(V::object($attachment, 'addon'), 'id') === $addon) {
                $keys[] = $name.'_URL';
                $keys[] = $name.'_TLS_URL';
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, array<array-key, mixed>>  $pipelines
     * @param  array<string, array{pipeline: string, stage: string}>  $couplings
     * @param  array<string, array{app: array<array-key, mixed>, formation: list<array<array-key, mixed>>, buildpacks: list<string>, vars: array<string, string>, addons: list<array<array-key, mixed>>, attachments: list<array<array-key, mixed>>, domains: list<array<array-key, mixed>>, repository: ?string}>  $read
     * @param  array<string, array{database: SourceDatabase, owner: string, vars: list<string>}>  $databases
     * @param  array<string, true>  $review
     * @param  array<string, array<array-key, mixed>>  $reviewVariables
     * @return list<SourceProject>
     */
    private function projects(array $pipelines, array $couplings, array $read, array $databases, array $review, array $reviewVariables): array
    {
        /** @var array<string, array{name: string, stages: array<string, list<string>>}> $groups project ref => name and app ids per stage */
        $groups = [];

        foreach ($read as $appId => $data) {
            $coupling = $couplings[$appId] ?? null;
            $ref = $coupling['pipeline'] ?? $appId;
            $groups[$ref] ??= ['name' => (string) V::string($coupling === null ? $data['app'] : $pipelines[$coupling['pipeline']], 'name'), 'stages' => []];
            $groups[$ref]['stages'][$coupling['stage'] ?? 'production'][] = $appId;
        }

        foreach (array_keys($review) as $pipeline) {
            $groups[$pipeline] ??= ['name' => (string) V::string($pipelines[$pipeline], 'name'), 'stages' => []];
        }

        $projects = [];

        foreach ($groups as $ref => $group) {
            uksort($group['stages'], static fn (string $a, string $b): int => (self::STAGES[$a] ?? 9) <=> (self::STAGES[$b] ?? 9));
            $production = $group['stages']['production'] ?? [];
            $environments = [];

            foreach ($group['stages'] as $stage => $appIds) {
                $isProduction = $stage === 'production' || ($production === [] && $environments === []);
                $services = [];

                // One app per stage on both sides: the stage's items carry production's refs (`<ref>@<app>`), so they match.
                $twin = ! $isProduction && count($appIds) === 1 && count($production) === 1 ? $production[0] : null;

                foreach ($appIds as $appId) {
                    array_push($services, ...$this->services($read[$appId], $databases, $twin, $isProduction ? ($reviewVariables[$ref] ?? []) : []));
                }

                $environments[] = new SourceEnvironment(
                    ref: $ref.':'.$stage,
                    name: $stage,
                    isProduction: $isProduction,
                    services: $services,
                    databases: array_values(array_map(static fn (array $entry): SourceDatabase => $entry['database'], array_filter($databases, static fn (array $entry): bool => in_array($entry['owner'], $appIds, true)))),
                );
            }

            if (isset($review[$ref])) {
                $environments[] = new SourceEnvironment(ref: $ref.':review', name: 'review apps', ephemeral: true);
            }

            $projects[] = new SourceProject(ref: $ref, name: $group['name'], environments: $environments);
        }

        return $projects;
    }

    /**
     * The services of one app: a service per running process type.
     *
     * @param  array{app: array<array-key, mixed>, formation: list<array<array-key, mixed>>, buildpacks: list<string>, vars: array<string, string>, addons: list<array<array-key, mixed>>, attachments: list<array<array-key, mixed>>, domains: list<array<array-key, mixed>>, repository: ?string}  $data
     * @param  array<string, array{database: SourceDatabase, owner: string, vars: list<string>}>  $databases
     * @param  array<array-key, mixed>  $reviewVariables  the pipeline's review app config vars (production only)
     * @return list<SourceService>
     */
    private function services(array $data, array $databases, ?string $twin, array $reviewVariables): array
    {
        $app = $data['app'];
        $id = (string) V::string($app, 'id');
        $name = (string) V::string($app, 'name');
        $stack = V::string(V::object($app, 'stack'), 'name') ?? V::string(V::object($app, 'build_stack'), 'name');
        $git = $data['repository'] === null ? new SourceGit(HerokuReader::PROVIDER, $name) : new SourceGit('github', $data['repository']);
        $build = $this->build($stack, $data['buildpacks']);
        $variables = $this->variables($data, $databases);
        $release = null;
        $processes = [];
        $idle = [];

        foreach ($data['formation'] as $row) {
            $type = V::string($row, 'type');

            if ($type === null || preg_match('/^[A-Za-z0-9_-]{1,63}$/', $type) !== 1) {
                continue;
            }

            if ($type === 'release') {
                $release = V::string($row, 'command');

                continue;
            }

            $quantity = V::int($row, 'quantity') ?? 0;

            if ($quantity === 0 && $type !== 'web') {
                $idle[$type] = V::string($row, 'command');

                continue;
            }

            $processes[$type] = $row;
        }

        if ($processes === []) {
            $this->warnings[] = "{$name} runs no processes at Heroku, so it isn’t imported.";

            return [];
        }

        $addonNotes = [];
        $scheduler = false;

        foreach ($data['addons'] as $addon) {
            $service = V::string(V::object($addon, 'addon_service'), 'name');
            $plan = V::string(V::object($addon, 'plan'), 'name') ?? $service;

            if ($service === 'scheduler') {
                $scheduler = true;
            } elseif (! in_array($service, ['heroku-postgresql', 'heroku-redis'], true) && $service !== null) {
                $addonNotes[] = new SourceUnsupported(UnsupportedFeature::Other, "The add-on {$plan} keeps running at its provider; its config vars are copied.");
            }
        }

        $services = [];

        foreach ($processes as $type => $row) {
            $web = $type === 'web';
            $ref = ($twin ?? $id).'/'.$type.($twin === null ? '' : '@'.$id);
            $quantity = V::int($row, 'quantity') ?? 1;
            $unsupported = $web ? $addonNotes : [];
            $tasks = [];

            if ($web && $scheduler) {
                foreach ($idle as $task => $command) {
                    if ($command !== null) {
                        $tasks[] = new SourceSchedule(name: $task, command: $command);
                        unset($idle[$task]);
                    }
                }

                if ($tasks === []) {
                    $unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, "Heroku Scheduler jobs can’t be read through Heroku’s API. Add them as crons of {$name} after the import (heroku addons:open scheduler --app {$name} lists them).");
                }
            }

            $services[] = new SourceService(
                ref: $ref,
                name: $web ? $name : "{$name}-{$type}",
                kind: $web ? SourceServiceKind::App : SourceServiceKind::Worker,
                git: $git,
                build: $build,
                start: V::string($row, 'command'),
                release: $web ? $release : null,
                replicas: max(1, $quantity),
                tasks: $tasks,
                domains: $web ? $this->domains($data['domains']) : [],
                variables: $web ? [...$variables, ...$this->previewVariables($reviewVariables)] : $variables,
                unsupported: $unsupported,
            );
        }

        foreach (array_keys($idle) as $type) {
            $this->warnings[] = "{$type} of {$name} is scaled to 0 at Heroku, so it isn’t imported.";
        }

        if ($scheduler && ! isset($processes['web'])) {
            $this->warnings[] = "{$name} uses Heroku Scheduler, whose jobs can’t be read through Heroku’s API. Add them as crons after the import.";
        }

        return $services;
    }

    /**
     * Heroku Docker builds (`heroku.yml`, the `container` stack) build the
     * Dockerfile; official language buildpacks become launchroom's
     * detection (Railpack builds the same languages); anything else keeps
     * the buildpacks flag so the plan says to check the first build.
     *
     * @param  list<string>  $buildpacks
     */
    private function build(?string $stack, array $buildpacks): SourceBuild
    {
        if ($stack === 'container') {
            return new SourceBuild(SourceBuilder::Dockerfile, dockerfile: 'Dockerfile');
        }

        $official = array_all($buildpacks, static function (string $pack): bool {
            $pack = strtolower($pack);

            return preg_match('#^(?:heroku/|https://github\.com/heroku/heroku-buildpack-|https://buildpack-registry\.s3\.amazonaws\.com/buildpacks/heroku/)([a-z]+)#', $pack, $m) === 1 && in_array($m[1], self::LANGUAGES, true);
        });

        return new SourceBuild($official ? SourceBuilder::Railpack : SourceBuilder::Buildpacks);
    }

    /**
     * An app's config vars. The URL an attached Heroku Postgres or Key-Value
     * Store sets is a reference to that database.
     *
     * @param  array{app: array<array-key, mixed>, formation: list<array<array-key, mixed>>, buildpacks: list<string>, vars: array<string, string>, addons: list<array<array-key, mixed>>, attachments: list<array<array-key, mixed>>, domains: list<array<array-key, mixed>>, repository: ?string}  $data
     * @param  array<string, array{database: SourceDatabase, owner: string, vars: list<string>}>  $databases
     * @return list<SourceVariable>
     */
    private function variables(array $data, array $databases): array
    {
        /** @var array<string, string> $targets config var key => database ref */
        $targets = [];

        foreach ($data['attachments'] as $attachment) {
            $addon = V::string(V::object($attachment, 'addon'), 'id');

            if ($addon !== null && isset($databases[$addon])) {
                foreach ($this->attachmentKeys([$attachment], $addon) as $key) {
                    $targets[$key] = $addon;
                }
            }
        }

        $variables = [];

        foreach ($data['vars'] as $key => $ref) {
            $secret = VariableType::suggestFor($key) === VariableType::Secret;
            $target = $targets[$key] ?? null;

            if ($target === null) {
                $variables[] = new SourceVariable(key: $key, value: $ref, secret: $secret);

                continue;
            }

            $placeholder = '${{'.$target.'.'.$key.'}}';
            $variables[] = new SourceVariable(
                key: $key,
                value: $ref,
                secret: true,
                template: $this->values->seal($placeholder),
                references: [new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Url, key: $key, target: $target)],
            );
        }

        return $variables;
    }

    /**
     * The pipeline's review app config vars, as preview values.
     *
     * @param  array<array-key, mixed>  $vars
     * @return list<SourceVariable>
     */
    private function previewVariables(array $vars): array
    {
        $variables = [];

        foreach ($vars as $key => $value) {
            if (is_string($value) || is_int($value)) {
                $variables[] = new SourceVariable(key: (string) $key, value: $this->values->seal((string) $value), secret: VariableType::suggestFor((string) $key) === VariableType::Secret, preview: true);
            }
        }

        return $variables;
    }

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return list<SourceDomain>
     */
    private function domains(array $rows): array
    {
        $domains = [];

        foreach ($rows as $row) {
            $hostname = V::string($row, 'hostname');

            if ($hostname === null) {
                continue;
            }

            $cname = V::string($row, 'cname');
            $domains[] = new SourceDomain(
                hostname: strtolower($hostname),
                generated: V::string($row, 'kind') === 'heroku' || str_ends_with(strtolower($hostname), '.herokuapp.com'),
                // Heroku isn't a DNS host: the record it asks for at the user's DNS provider, for the cutover hint.
                sourceRecords: $cname === null ? [] : ['CNAME '.strtolower($hostname).' '.strtolower($cname)],
            );
        }

        return $domains;
    }

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return list<array<array-key, mixed>>
     */
    private function sorted(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => (V::int($a, 'ordinal') ?? 0) <=> (V::int($b, 'ordinal') ?? 0));

        return $rows;
    }

    private function tick(DiscoveryPhase $phase, int $requests = 1): void
    {
        $this->done += $requests;
        $this->progress->report($phase, $this->done, max($this->total, $this->done));
    }
}
