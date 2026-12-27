<?php

declare(strict_types=1);

use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\AdvanceDeployment;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Servers\RecordReport;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\Report;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Services\CreateServiceData;
use App\Enums\DaemonFeature;
use App\Enums\DeploymentStatus;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\WorkloadRole;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Services\NodeStates\EdgeAssets;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| Hashed assets served by the edge (D171, docs/05 §4.5): a Next.js app keeps
| its containers, every edge copies its /_next/static and serves it, together
| with the files of earlier versions.
*/

const EA_SHA = '4015b57a143aec5156fd1444a017a32137a3fd0f';
const EA_ROOT = '/app/.next/standalone/.next/static';
const EA_NEXT = [
    'nextVersion' => '16.5.3', 'middleware' => false, 'imageOptimization' => true, 'sharp' => true, 'cacheHandler' => false,
    'routes' => ['appPages' => 1, 'appRoutes' => 0, 'pages' => 0, 'pagesApi' => 0, 'staticFiles' => 9, 'prerendered' => 1, 'isr' => 0, 'edge' => 0],
];

beforeEach(function (): void {
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::resolve();
    Http::fake(['http://git-fixtures:8080/*' => static fn (): PromiseInterface => GitFixtures::advertise(EA_SHA, 'main')]);

    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    [$this->server] = Projects::server($this->team);
    eaFeatures($this->server);
    $this->project = Projects::create($this->team, 'site');
    $this->production = $this->project->production()->sole();
    $this->web = resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => 'web',
        'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
    $this->actingAs($this->developer)
        ->post(route('projects.domains.store', [$this->project, $this->production, $this->web]), ['hostname' => 'next.example.com'])
        ->assertSessionHasNoErrors();
});

function eaFeatures(Server $server, bool $assets = true): void
{
    $features = array_map(static fn (DaemonFeature $feature): string => $feature->value, DaemonFeature::cases());
    $server->forceFill(['daemon_features' => $assets ? $features : array_values(array_diff($features, [DaemonFeature::EdgeAssets->value]))])->save();
}

function eaImage(Service $service, string $digit): string
{
    return '127.0.0.1:5000/apps/'.strtolower($service->public_id).'@sha256:'.str_repeat($digit, 64);
}

/**
 * Deploys production and completes a Next.js build with an image of $digit.
 *
 * @param  array<string, mixed>|null  $assets  overrides; null: the build reports none
 */
function eaDeploy(Environment $environment, Server $server, Service $app, string $digit = 'd', ?array $assets = [], string $adapter = '0.4.0'): Deployment
{
    $instance = ServiceInstance::query()->where('service_id', $app->id)->sole();

    if (Deployment::query()->where('service_instance_id', $instance->id)->exists()) {
        // A new build of the same commit (a rebuild without cache).
        resolve(RedeployService::class)->handle($instance, null, null, AuditActor::system(), noCache: true);
    } else {
        resolve(DeployEnvironment::class)->handle($environment, null, AuditActor::system());
    }

    $deployment = eaLatest($app);
    $leased = resolve(LeaseTasks::class)->handle($server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 16, 'types' => ['build']]));
    $task = DaemonTask::query()->where('public_id', $leased[0]->id)->sole();

    resolve(CompleteTask::class)->handle($server, $task, TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt, 'outcome' => 'succeeded', 'build' => [
            'image' => eaImage($app, $digit),
            'durationMs' => 12000,
            'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'provider' => 'node', 'port' => 3000, 'next' => EA_NEXT + ['adapterVersion' => $adapter],
                ...($assets === null ? [] : ['assets' => [...['root' => EA_ROOT, 'path' => '/_next/static', 'version' => "dpl_{$digit}"], ...$assets]])],
            'secretsHash' => str_repeat('e', 64),
        ],
    ]));

    return $deployment->refresh();
}

function eaLatest(Service $service): Deployment
{
    return Deployment::query()->whereHas('serviceInstance', static fn (Builder $query) => $query->where('service_id', $service->id))->latest('id')->firstOrFail();
}

/**
 * A full report like launchroomd's: workloads healthy, every static site of
 * the latest NodeState in $state (per-site overrides in $sites).
 *
 * @param  array<string, array<string, mixed>>  $sites  site id => status fields
 */
function eaReport(Server $server, string $state = 'ready', array $sites = []): void
{
    static $seq = 0;
    $seq++;
    $server->refresh();
    $document = Projects::nodeState($server);
    $workloads = Placement::query()->where('server_id', $server->id)->orderBy('id')->get()->map(static fn (Placement $placement): array => [
        'id' => $placement->workload_id,
        'phase' => $placement->role === WorkloadRole::Draining && $placement->drain_until?->lessThanOrEqualTo(now()) ? 'exited' : 'healthy',
        'observedAt' => now()->addMilliseconds($seq)->utc()->format('Y-m-d\TH:i:s.v\Z'),
        'restartCount' => 0,
        'containerId' => str_repeat('c', 64),
    ])->values()->all();
    $statuses = array_map(static fn (array $site): array => $sites[$site['id']] ?? ['id' => $site['id'], 'state' => $state, ...($state === 'ready' ? ['files' => 42, 'bytes' => 1843200] : [])], $document['staticSites'] ?? []);

    resolve(RecordReport::class)->handle($server, Report::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1',
        'kind' => 'Report',
        'serverId' => $server->public_id,
        'observedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'seq' => (int) (microtime(true) * 1_000_000) + $seq,
        'full' => true,
        'appliedVersion' => $server->desired_version,
        'workloads' => $workloads,
        ...($statuses === [] ? [] : ['staticSites' => array_map(static fn (array $status): array => ['id' => $status['id'], ...$status], $statuses)]),
    ]));
}

/**
 * @param  array<string, mixed>|null  $assets
 */
function eaLive(Environment $environment, Server $server, Service $app, string $digit, ?array $assets = []): Deployment
{
    $deployment = eaDeploy($environment, $server, $app, $digit, $assets);

    foreach (range(1, 4) as $round) {
        eaReport($server);
    }

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::Active);

    return $deployment;
}

function eaSite(Service $app, string $digit): string
{
    return StaticSiteSpec::idFor(eaImage($app, $digit), EA_ROOT);
}

/**
 * @return array<string, mixed>
 */
function eaRoute(Server $server): array
{
    return collect(Projects::domainRoutes($server))->sole(static fn (array $route): bool => $route['hosts'][0] === 'next.example.com');
}

test('the edge gets the hashed files of the running version and the ones before', function (): void {
    eaLive($this->production, $this->server, $this->web, 'a', ['headers' => ['x-frame-options' => 'DENY']]);

    expect(eaRoute($this->server)['upstreams'])->toHaveCount(1)
        ->and(eaRoute($this->server)['assets'])->toBe(['path' => '/_next/static', 'versions' => [['site' => eaSite($this->web, 'a'), 'version' => 'dpl_a']], 'headers' => ['x-frame-options' => 'DENY']]);

    eaLive($this->production, $this->server, $this->web, 'b');
    $document = Projects::latestDocument($this->server);

    expect(eaRoute($this->server)['assets'])->toBe(['path' => '/_next/static', 'versions' => [
        ['site' => eaSite($this->web, 'b'), 'version' => 'dpl_b'],
        ['site' => eaSite($this->web, 'a'), 'version' => 'dpl_a'],
    ]])
        ->and(array_column(json_decode($document, true)['staticSites'], 'root'))->toBe([EA_ROOT, EA_ROOT])
        ->and(ProtocolSchemas::errors('node-state', $document))->toBe([]);
});

test('files stay for a week after they were replaced, the previous version\'s always, a pruned image\'s never', function (): void {
    $first = eaLive($this->production, $this->server, $this->web, 'a');
    $this->travel(1)->days();
    $second = eaLive($this->production, $this->server, $this->web, 'b');
    $this->travel(1)->days();
    eaLive($this->production, $this->server, $this->web, 'c');
    $kept = fn (): array => array_column(array_map(static fn (Deployment $deployment): array => ['id' => $deployment->id], resolve(EdgeAssets::class)->deployments($this->team->id)[$first->service_instance_id]), 'id');

    expect($kept())->toHaveCount(3);

    $this->travel(8)->days();
    expect($kept())->toBe([eaLatest($this->web)->id, $second->id]);

    $second->forceFill(['image_pruned_at' => now()])->save();
    expect($kept())->not->toContain($second->id);
});

test('a new version waits for its files on the edge, at most a minute', function (): void {
    eaLive($this->production, $this->server, $this->web, 'a');
    $deployment = eaDeploy($this->production, $this->server, $this->web, 'b');
    $pending = [eaSite($this->web, 'b') => ['id' => eaSite($this->web, 'b'), 'state' => 'pending']];

    foreach (range(1, 3) as $round) {
        eaReport($this->server, sites: $pending);
    }

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::HealthChecking)
        ->and(eaRoute($this->server)['upstreams'])->toHaveCount(1);

    $this->travel(EdgeAssets::WAIT_SECONDS + 1)->seconds();
    resolve(AdvanceDeployment::class)->handle($deployment->id);
    eaReport($this->server, sites: $pending);
    expect($deployment->refresh()->status)->toBe(DeploymentStatus::Active);
});

test('files that can\'t be copied don\'t fail the deployment', function (): void {
    $deployment = eaDeploy($this->production, $this->server, $this->web, 'a');
    $failed = [eaSite($this->web, 'a') => ['id' => eaSite($this->web, 'a'), 'state' => 'failed', 'failure' => 'disk', 'message' => 'no space left']];

    foreach (range(1, 4) as $round) {
        eaReport($this->server, sites: $failed);
    }

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::Active);
});

test('versions for another path are left out, and a version without assets ends it', function (): void {
    eaLive($this->production, $this->server, $this->web, 'a');
    eaLive($this->production, $this->server, $this->web, 'b', ['path' => '/shop/_next/static']);
    expect(array_column(eaRoute($this->server)['assets']['versions'], 'version'))->toBe(['dpl_b']);

    eaLive($this->production, $this->server, $this->web, 'c', null);
    expect(eaRoute($this->server))->not->toHaveKey('assets');
});

test('an edge without the feature leaves the files to the app', function (): void {
    eaFeatures($this->server, assets: false);
    eaLive($this->production, $this->server, $this->web, 'a');

    expect(eaRoute($this->server))->not->toHaveKey('assets')
        ->and(Projects::nodeState($this->server))->not->toHaveKey('staticSites');
});

test('a Next.js app has 30 seconds to finish after(), once it was built with an adapter that says so', function (string $adapter, ?array $stop): void {
    eaDeploy($this->production, $this->server, $this->web, 'a', [], $adapter);

    expect(Projects::nodeState($this->server)['workloads'][0]['stop'] ?? null)->toBe($stop);
})->with([['0.4.0', ['signal' => 'SIGTERM', 'timeout' => '30s']], ['0.3.0', null]]);
