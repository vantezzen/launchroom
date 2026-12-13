<?php

declare(strict_types=1);

use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\AdvanceDeployment;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\PromoteStagedDeployment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Deployments\RollbackDeployment;
use App\Actions\Registry\IssueDaemonRegistryToken;
use App\Actions\Servers\RecordReport;
use App\Actions\Servers\RenderNodeState;
use App\Actions\Services\CreateService;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Canvas\StaticRuntimeSettingData;
use App\Data\Protocol\V1\BuildSummary;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\Report;
use App\Data\Protocol\V1\StaticSiteSpec;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Registry\RegistryTokenRequest;
use App\Data\Services\CreateServiceData;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\DaemonFeature;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentStepName;
use App\Enums\Hibernation\HibernationBlocker;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\WorkloadRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Queries\CanvasGraph;
use App\Queries\DeploymentDetailView;
use App\Queries\ServiceSettings;
use App\Services\Hibernation\HibernationEligibility;
use App\Services\NodeStates\StaticSites;
use App\Services\Registry\RegistryTokenKeyFile;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| Static sites served by the edge (D149, docs/04 §3.3): a static build gets
| no placements; every edge copies the files from the image and serves
| them, the health check waits for their reports, and routing drains the
| previous containers as usual.
*/

const ST_SHA = '4015b57a143aec5156fd1444a017a32137a3fd0f';

beforeEach(function (): void {
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::resolve();
    Http::fake(['http://git-fixtures:8080/*' => static fn (): PromiseInterface => GitFixtures::advertise(ST_SHA, 'main')]);

    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    [$this->server] = Projects::server($this->team);
    stFeatures($this->server, all: true);
    $this->project = Projects::create($this->team, 'site');
    $this->production = $this->project->production()->sole();
    $this->web = resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => 'web',
        'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
    $this->actingAs($this->developer)
        ->post(route('projects.domains.store', [$this->project, $this->production, $this->web]), ['hostname' => 'site.example.com'])
        ->assertSessionHasNoErrors();
});

function stFeatures(Server $server, bool $all): void
{
    $features = array_map(static fn (DaemonFeature $feature): string => $feature->value, DaemonFeature::cases());
    $server->forceFill(['daemon_features' => $all ? $features : array_values(array_diff($features, [DaemonFeature::EdgeStatic->value]))])->save();
}

function stImage(Service $service, string $digit): string
{
    return '127.0.0.1:5000/apps/'.strtolower($service->public_id).'@sha256:'.str_repeat($digit, 64);
}

/**
 * Deploys production and completes its build with $summary (a static site
 * from /app/dist by default) and an image of $digit.
 *
 * @param  array<string, mixed>|null  $static
 */
function stDeploy(Environment $environment, Server $server, Service $app, string $digit = 'd', ?array $static = ['root' => '/app/dist', 'spa' => true]): Deployment
{
    $instance = ServiceInstance::query()->where('service_id', $app->id)->sole();

    if (Deployment::query()->where('service_instance_id', $instance->id)->exists()) {
        // A new build of the same commit (a rebuild without cache).
        resolve(RedeployService::class)->handle($instance, null, null, AuditActor::system(), noCache: true);
    } else {
        resolve(DeployEnvironment::class)->handle($environment, null, AuditActor::system());
    }

    $deployment = stLatest($app);
    $leased = resolve(LeaseTasks::class)->handle($server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 16, 'types' => ['build']]));
    $task = DaemonTask::query()->where('public_id', $leased[0]->id)->sole();

    resolve(CompleteTask::class)->handle($server, $task, TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt, 'outcome' => 'succeeded', 'build' => [
            'image' => stImage($app, $digit),
            'durationMs' => 12000,
            'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'provider' => 'node', 'port' => 3000, ...($static === null ? [] : ['static' => $static])],
            'secretsHash' => str_repeat('e', 64),
        ],
    ]));

    return $deployment->refresh();
}

function stLatest(Service $service): Deployment
{
    return Deployment::query()->whereHas('serviceInstance', static fn (Builder $query) => $query->where('service_id', $service->id))->latest('id')->firstOrFail();
}

/**
 * A full report like launchroomd's: workloads healthy, every static site of
 * the latest NodeState in $state (per-site overrides in $sites).
 *
 * @param  array<string, array<string, mixed>>  $sites  site id => status fields
 */
function stReport(Server $server, string $state = 'ready', array $sites = []): void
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
 * Deploys a static build and reports it ready until it is live.
 */
function stLive(Environment $environment, Server $server, Service $app, string $digit = 'd'): Deployment
{
    $deployment = stDeploy($environment, $server, $app, $digit);

    foreach (range(1, 3) as $round) {
        stReport($server);
    }

    return $deployment->refresh();
}

/**
 * @return array<string, array<string, mixed>> domain routes by first host
 */
function stRoutes(Server $server): array
{
    return collect(Projects::domainRoutes($server))->keyBy(static fn (array $route): string => $route['hosts'][0])->all();
}

test('a static build rolls out without placements, waits for the edge\'s files and serves them', function (): void {
    $deployment = stDeploy($this->production, $this->server, $this->web);
    $site = StaticSiteSpec::idFor(stImage($this->web, 'd'), '/app/dist');

    expect($deployment->status)->toBe(DeploymentStatus::HealthChecking)
        ->and($deployment->static_site)->toBe($site)
        ->and(Placement::query()->where('deployment_id', $deployment->id)->exists())->toBeFalse();

    $document = Projects::latestDocument($this->server);
    $state = json_decode($document, true);
    expect(ProtocolSchemas::errors('node-state', $document))->toBe([])
        ->and($state['staticSites'])->toBe([['id' => $site, 'image' => stImage($this->web, 'd'), 'root' => '/app/dist', 'service' => $this->web->public_id]])
        ->and($state['workloads'])->toBe([]);

    // Copying: the deployment waits.
    stReport($this->server, 'pending');
    expect($deployment->refresh()->status)->toBe(DeploymentStatus::HealthChecking);

    stReport($this->server);
    stReport($this->server);
    $deployment->refresh();
    $health = DeploymentStep::query()->where('deployment_id', $deployment->id)->where('name', DeploymentStepName::Health->value)->sole();

    expect($deployment->status)->toBe(DeploymentStatus::Active)
        ->and($health->meta)->toMatchArray(['files' => 42, 'bytes' => 1843200])
        ->and(ServiceInstance::query()->where('service_id', $this->web->id)->sole()->active_deployment_id)->toBe($deployment->id);

    $route = stRoutes($this->server)['site.example.com'];
    expect($route['upstreams'])->toBe([])
        ->and($route['static'])->toBe(['site' => $site, 'spa' => true])
        ->and($route['service'])->toStartWith('sin_')
        ->and(ProtocolSchemas::errors('node-state', Projects::latestDocument($this->server)))->toBe([]);
});

test('a failed copy fails the deployment with the reason in words', function (string $failure, string $message, DeploymentFailureClass $class): void {
    $deployment = stDeploy($this->production, $this->server, $this->web);

    stReport($this->server, 'failed', [(string) $deployment->static_site => ['id' => (string) $deployment->static_site, 'state' => 'failed', 'failure' => $failure, 'message' => 'copy: no space left']]);
    $deployment->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_class)->toBe($class)
        ->and($deployment->failure_message)->toBe(str_replace('SERVER', $this->server->name, $message))
        // The failed site leaves the edge.
        ->and(Projects::nodeState($this->server))->not->toHaveKey('staticSites');
})->with([
    ['image', 'An edge server couldn’t pull the build.', DeploymentFailureClass::Transient],
    ['no_root', 'The build has no folder /app/dist.', DeploymentFailureClass::BuildError],
    ['too_large', 'The build output is larger than 1 GiB.', DeploymentFailureClass::BuildError],
    ['too_many_files', 'The build output has more than 100,000 files.', DeploymentFailureClass::BuildError],
    ['disk', 'SERVER doesn’t have enough free disk for the files.', DeploymentFailureClass::PlacementError],
    ['internal', 'SERVER couldn’t copy the files: copy: no space left', DeploymentFailureClass::RuntimeError],
]);

test('copying the files is bounded by the static time limit', function (): void {
    $deployment = stDeploy($this->production, $this->server, $this->web);
    stReport($this->server, 'pending');

    $this->travel(config()->integer('launchroom.deployments.static_timeout_seconds') + 5)->seconds();
    // The sweep advances it.
    resolve(AdvanceDeployment::class)->handle($deployment->id);
    $deployment->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_class)->toBe(DeploymentFailureClass::HealthTimeout)
        ->and($deployment->failure_message)->toBe("{$this->server->name} didn’t finish copying the build’s files within 10 minutes.");
});

test('a container switches to static: its placements drain after the route switch, and back', function (): void {
    $container = stDeploy($this->production, $this->server, $this->web, 'a', static: null);

    foreach (range(1, 4) as $round) {
        stReport($this->server);
    }

    expect($container->refresh()->status)->toBe(DeploymentStatus::Active)
        ->and($container->static_site)->toBeNull()
        ->and(stRoutes($this->server)['site.example.com']['upstreams'])->not->toBe([]);

    $static = stDeploy($this->production, $this->server, $this->web, 'b');
    expect(Placement::query()->where('deployment_id', $container->id)->sole()->role)->toBe(WorkloadRole::Serving);

    // Files ready, then the edge applies the switched routes.
    stReport($this->server);
    stReport($this->server);
    expect($static->refresh()->status)->toBe(DeploymentStatus::Active)
        ->and(Placement::query()->where('deployment_id', $container->id)->sole()->role)->toBe(WorkloadRole::Draining)
        ->and($container->refresh()->status)->toBe(DeploymentStatus::Superseded)
        ->and(stRoutes($this->server)['site.example.com'])->toHaveKey('static');

    // And back to a container: the static site stays on the edge for a rollback.
    $again = stDeploy($this->production, $this->server, $this->web, 'c', static: null);

    foreach (range(1, 4) as $round) {
        stReport($this->server);
    }

    $state = Projects::nodeState($this->server);
    expect($again->refresh()->status)->toBe(DeploymentStatus::Active)
        ->and($again->static_site)->toBeNull()
        ->and(stRoutes($this->server)['site.example.com'])->not->toHaveKey('static')
        ->and(array_column($state['staticSites'], 'id'))->toBe([$static->static_site]);
});

test('an edge without edgeStatic keeps a static build in a container and says which server to update', function (): void {
    stFeatures($this->server, all: false);
    $deployment = stDeploy($this->production, $this->server, $this->web);

    $rollout = DeploymentStep::query()->where('deployment_id', $deployment->id)->where('name', DeploymentStepName::Rollout->value)->sole();

    expect($deployment->static_site)->toBeNull()
        ->and(Placement::query()->where('deployment_id', $deployment->id)->exists())->toBeTrue()
        ->and($rollout->meta['note'] ?? null)->toBe("Runs as a container because {$this->server->name} runs an older launchroom. Update it to serve the site from the edge.")
        ->and(Projects::nodeState($this->server))->not->toHaveKey('staticSites');
});

test('a start command of the service keeps a static build in a container', function (): void {
    $instance = ServiceInstance::query()->where('service_id', $this->web->id)->sole();
    resolve(UpdateServiceSettings::class)->handle($instance, UpdateServiceSettingsData::from(['deploy' => [...$instance->deploy->toArray(), 'startCommand' => ['npx', 'serve', 'dist']]]));

    $deployment = stDeploy($this->production, $this->server, $this->web);

    expect($deployment->static_site)->toBeNull()
        ->and(Placement::query()->where('deployment_id', $deployment->id)->exists())->toBeTrue();
});

test('edges keep the live site and the last three superseded ones, and a rollback serves kept files at once', function (): void {
    $deployments = [];

    foreach (['1', '2', '3', '4', '5'] as $digit) {
        $deployments[] = stLive($this->production, $this->server, $this->web, $digit);
    }

    expect(array_map(static fn (Deployment $deployment): DeploymentStatus => $deployment->refresh()->status, $deployments))
        ->toBe([DeploymentStatus::Superseded, DeploymentStatus::Superseded, DeploymentStatus::Superseded, DeploymentStatus::Superseded, DeploymentStatus::Active]);

    $kept = array_column(Projects::nodeState($this->server)['staticSites'], 'id');
    $expected = array_map(static fn (Deployment $deployment): string => (string) $deployment->static_site, array_slice($deployments, 1));
    sort($expected);
    expect($kept)->toBe($expected)
        ->and(resolve(StaticSites::class)->deployments($this->team->id))->toHaveCount(4)
        // Visitors of earlier versions keep getting their hashed assets, newest first.
        ->and(stRoutes($this->server)['site.example.com']['static']['fallback'])->toBe([$deployments[3]->static_site, $deployments[2]->static_site, $deployments[1]->static_site]);

    // The registry lets the edge pull every image it keeps files of.
    $keys = sys_get_temp_dir().'/launchroom-registry-'.bin2hex(random_bytes(6));
    config(['launchroom.registry.token_key_path' => $keys.'/registry-token.es256.pem', 'launchroom.registry.token_public_key_path' => $keys.'/public/registry-token.pub.pem']);
    RegistryTokenKeyFile::create(config('launchroom.registry.token_key_path'), config('launchroom.registry.token_public_key_path'));
    $token = resolve(IssueDaemonRegistryToken::class)->handle($this->server->refresh(), RegistryTokenRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'RegistryTokenRequest', 'scopes' => [['repository' => 'apps/'.strtolower($this->web->public_id), 'actions' => ['pull']]]]));
    expect($token->scopes)->toHaveCount(1);

    // Roll back to the oldest kept one: the edge already has its files.
    $target = $deployments[1];
    $rollback = resolve(RollbackDeployment::class)->handle($target, $this->developer, AuditActor::system());
    stReport($this->server);
    $rollback->refresh();

    expect($rollback->static_site)->toBe($target->static_site)
        ->and($rollback->status)->toBe(DeploymentStatus::Active)
        ->and(stRoutes($this->server)['site.example.com']['static']['site'])->toBe($target->static_site);
});

test('a staged static deployment gets its immutable URL and goes live on promote', function (): void {
    $live = stLive($this->production, $this->server, $this->web, '1');
    $staged = stDeploy($this->production, $this->server, $this->web, '2');
    $staged->forceFill(['hold_traffic' => true])->save();
    stReport($this->server);

    $staged->refresh();
    $immutable = collect(Projects::nodeState($this->server)['routes'])->firstWhere('id', 'rt_'.substr($staged->public_id, 4));

    expect($staged->status)->toBe(DeploymentStatus::Ready)
        ->and(stRoutes($this->server)['site.example.com']['static']['site'])->toBe($live->static_site)
        ->and($immutable)->not->toBeNull()
        ->and($immutable['static']['site'] ?? null)->toBe($staged->static_site)
        ->and($immutable['upstreams'] ?? null)->toBe([]);

    resolve(PromoteStagedDeployment::class)->handle($staged, AuditActor::system());
    stReport($this->server);

    expect($staged->refresh()->status)->toBe(DeploymentStatus::Active)
        ->and(stRoutes($this->server)['site.example.com']['static']['site'])->toBe($staged->static_site);
});

test('a static service can\'t hibernate: there is nothing to wake', function (): void {
    stLive($this->production, $this->server, $this->web);
    $instance = ServiceInstance::query()->where('service_id', $this->web->id)->sole();
    $eligibility = resolve(HibernationEligibility::class)->forInstance($instance);

    expect($eligibility->general?->code)->toBe(HibernationBlocker::StaticSite)
        ->and($eligibility->general?->text)->toBe('Served by the edge, so there is nothing to wake.')
        ->and($eligibility->general?->fix)->toBeNull()
        ->and(Projects::nodeState($this->server))->not->toHaveKey('hibernation');
});

test('a registry token is refused for an app image the edge keeps no files of', function (): void {
    $other = Team::factory()->create();
    [$server] = Projects::server($other);

    resolve(IssueDaemonRegistryToken::class)->handle($server, RegistryTokenRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'RegistryTokenRequest', 'scopes' => [['repository' => 'apps/'.strtolower($this->web->public_id), 'actions' => ['pull']]]]));
})->throws(DomainRuleViolation::class);

test('rendering for an edge without edgeStatic leaves the static route and the sites out', function (): void {
    stLive($this->production, $this->server, $this->web);
    stFeatures($this->server, all: false);
    $document = resolve(RenderNodeState::class)->handle($this->server->refresh())->version->document;
    $state = json_decode($document, true);

    expect(ProtocolSchemas::errors('node-state', $document))->toBe([])
        ->and($state)->not->toHaveKey('staticSites')
        ->and(stRoutes($this->server))->not->toHaveKey('site.example.com');
});

test('the canvas, the deployment page and Settings say a static site is served by the edge', function (): void {
    $deployment = stLive($this->production, $this->server, $this->web);
    $instance = ServiceInstance::query()->where('service_id', $this->web->id)->sole();
    $node = collect(resolve(CanvasGraph::class)->for($this->production)['nodes'])->firstWhere('id', $this->web->public_id);
    $detail = resolve(DeploymentDetailView::class)->get($deployment);
    $settings = resolve(ServiceSettings::class)->for($instance, $this->developer);

    expect($node?->servedByEdge)->toBeTrue()
        ->and($node?->status->label)->toBe('Live')
        ->and($detail->servedByEdge?->files)->toBe(42)
        ->and($detail->servedByEdge?->bytes)->toBe(1843200)
        ->and($settings->staticRuntime?->servedByEdge)->toBeTrue()
        ->and($settings->staticRuntime?->switchable)->toBeTrue()
        ->and($settings->staticRuntime?->line)->toBe('Served by the edge from the build’s files. It uses no memory and has nothing to wake.');
});

test('Settings names why a static build keeps its container', function (?array $startCommand, ?string $kept, string $line, bool $switchable): void {
    $summary = BuildSummary::validateAndCreate(['builder' => 'railpack', 'builderReason' => 'preset', ...($kept === null ? ['static' => ['root' => '/app/dist']] : ['staticKept' => $kept])]);
    $runtime = StaticRuntimeSettingData::of($summary, $startCommand);

    expect($runtime?->servedByEdge)->toBeFalse()
        ->and($runtime?->line)->toBe($line)
        ->and($runtime?->switchable)->toBe($switchable);
})->with([
    [['npx', 'serve'], null, 'Runs as a container because it has a start command.', false],
    [null, 'own-caddyfile', 'Runs as a container because the repository has its own Caddyfile.', false],
    [null, 'workspace', 'Runs as a container because it builds in a monorepo workspace.', false],
    [null, 'turned-off', 'Runs as a container because Run as a container is on.', true],
    [null, 'unknown-server', 'Runs as a container because launchroom couldn’t read its static server’s setup.', false],
]);

test('a static site of a protected environment is served only after the sign-in check, on its domain and its immutable URL', function (): void {
    config(['launchroom.previews.auth_url' => 'http://dashboard:8000/auth/preview']);
    $this->actingAs($this->developer)
        ->patch(route('projects.environments.protection', [$this->project, $this->production]), ['enabled' => true, 'exceptions' => ['/api/webhooks']])
        ->assertSessionHasNoErrors();

    $deployment = stLive($this->production, $this->server, $this->web);
    $site = StaticSiteSpec::idFor(stImage($this->web, 'd'), '/app/dist');
    $protection = ['forwardAuth' => ['url' => 'http://dashboard:8000/auth/preview', 'stripHeaders' => ['X-Launchroom-Bypass']], 'except' => ['/api/webhooks']];
    $routes = collect(Projects::domainRoutes($this->server));
    $domain = $routes->first(static fn (array $route): bool => $route['hosts'][0] === 'site.example.com');
    $immutable = $routes->first(static fn (array $route): bool => $route['hosts'][0] !== 'site.example.com' && ($route['static']['site'] ?? null) === $site);

    expect($deployment->status)->toBe(DeploymentStatus::Active)
        ->and($domain['static']['site'] ?? null)->toBe($site)
        ->and($domain['upstreams'] ?? [])->toBe([])
        ->and($domain['protection'] ?? null)->toBe($protection)
        ->and($immutable)->not->toBeNull()
        ->and($immutable['protection'] ?? null)->toBe($protection);
});
