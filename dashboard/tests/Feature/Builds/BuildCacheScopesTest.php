<?php

declare(strict_types=1);

use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CreateEnvironment;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Environments\CreateEnvironmentData;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Services\CreateServiceData;
use App\Data\Services\GitSource;
use App\Enums\BuildCacheScope;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\EnvironmentKind;
use App\Enums\Git\GitProviderKind;
use App\Enums\ServiceKind;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Queries\PromotionComparison;
use App\Services\Builds\BuildTasks;
use Illuminate\Contracts\Database\Query\Builder;
use Tests\Support\GitFixtures;
use Tests\Support\GitProviderFake;
use Tests\Support\Projects;

/*
| Build caches per trust domain (docs/04 §5): previews and fork previews
| never share mount caches, registry caches or images with production.
*/

const CS_SHA = '4015b57a143aec5156fd1444a017a32137a3fd0f';

beforeEach(function (): void {
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::fake(CS_SHA);

    $this->team = Team::factory()->create();
    [$this->server] = Projects::server($this->team);
    $this->project = Projects::create($this->team, 'shop');
    $this->production = $this->project->production()->sole();
    $this->web = resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => 'web',
        'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
});

function csEnvironment(Project $project, string $name, bool $fork): Environment
{
    $environment = resolve(CreateEnvironment::class)->handle($project, new CreateEnvironmentData($name), null, AuditActor::system());
    $environment->forceFill(['kind' => EnvironmentKind::Preview, 'secrets_withheld' => $fork])->save();

    return $environment->refresh();
}

function csDeploy(Environment $environment, Service $app): Deployment
{
    resolve(DeployEnvironment::class)->handle($environment, null, AuditActor::system());

    return Deployment::query()
        ->where('environment_id', $environment->id)
        ->whereHas('serviceInstance', static fn (Builder $query) => $query->where('service_id', $app->id))
        ->latest('id')
        ->firstOrFail();
}

function csBuildTask(Deployment $deployment): ?DaemonTask
{
    return DaemonTask::query()->where('deployment_id', $deployment->id)->where('type', DaemonTaskType::Build->value)->latest('id')->first();
}

function csFinish(Server $server, Service $app, string $digest): void
{
    $tasks = resolve(LeaseTasks::class)->handle($server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['build']]));
    expect($tasks)->toHaveCount(1);
    $task = DaemonTask::query()->where('public_id', $tasks[0]->id)->sole();

    resolve(CompleteTask::class)->handle($server, $task, TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt, 'outcome' => 'succeeded',
        'build' => ['image' => '127.0.0.1:5000/apps/'.strtolower($app->public_id).'@sha256:'.str_repeat($digest, 64), 'durationMs' => 1000, 'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'railpackVersion' => '0.42.0', 'provider' => 'node', 'port' => 3000]],
    ]));
}

test('each trust domain gets its own mount cache key and cache scope', function (): void {
    $svc = strtolower($this->web->public_id);
    $preview = csEnvironment($this->project, 'pr-1', false);
    $fork = csEnvironment($this->project, 'pr-2', true);

    $production = csBuildTask(csDeploy($this->production, $this->web));
    expect($production?->spec->cacheKey)->toBe($svc)
        ->and(isset($production?->spec->cacheScope))->toBeFalse()
        ->and($production?->required_features ?? [])->not->toContain(DaemonFeature::BuildCacheScopes->value);

    $previewTask = csBuildTask(csDeploy($preview, $this->web));
    expect($previewTask?->spec->cacheKey)->toBe($svc.'.preview')
        ->and($previewTask?->spec->cacheScope)->toBe('preview')
        ->and($previewTask?->required_features)->toContain(DaemonFeature::BuildCacheScopes->value);

    $forkTask = csBuildTask(csDeploy($fork, $this->web));
    expect($forkTask?->spec->cacheKey)->toBe($svc.'.fork.'.strtolower($fork->public_id))
        ->and($forkTask?->spec->cacheScope)->toBe('fork')
        ->and($forkTask?->required_features)->toContain(DaemonFeature::BuildCacheScopes->value);
});

test('production never reuses an image a fork preview built', function (): void {
    $fork = csEnvironment($this->project, 'pr-2', true);

    csDeploy($fork, $this->web);
    csFinish($this->server, $this->web, 'f');

    // Same commit, same build settings, no build variables: same build key.
    $production = csDeploy($this->production, $this->web);
    expect($production->plan?->reusedFrom)->toBeNull()
        ->and(csBuildTask($production))->not->toBeNull();
});

test('a preview\'s image is reused by previews and fork previews, never by production', function (): void {
    $preview = csEnvironment($this->project, 'pr-1', false);
    $other = csEnvironment($this->project, 'pr-3', false);
    $fork = csEnvironment($this->project, 'pr-2', true);

    $built = csDeploy($preview, $this->web);
    csFinish($this->server, $this->web, 'a');

    $reused = csDeploy($other, $this->web);
    expect($reused->plan?->reusedFrom)->toBe($built->public_id)
        ->and(csDeploy($fork, $this->web)->plan?->reusedFrom)->toBeIn([$built->public_id, $reused->public_id])
        ->and(csDeploy($this->production, $this->web)->plan?->reusedFrom)->toBeNull();
});

test('the cache scope follows the environment', function (): void {
    expect(BuildCacheScope::of($this->production))->toBe(BuildCacheScope::Lasting)
        ->and(BuildCacheScope::of(csEnvironment($this->project, 'pr-1', false)))->toBe(BuildCacheScope::Preview)
        ->and(BuildCacheScope::of(csEnvironment($this->project, 'pr-2', true)))->toBe(BuildCacheScope::Fork)
        ->and(BuildCacheScope::Fork->cacheKey('svc_ABC', 'env_DEF'))->toBe('svc_abc.fork.env_def')
        ->and(BuildCacheScope::Lasting->protocolValue())->toBeNull();
});

test('only a git connection allowed on a private network lets launchroomd clone from private addresses', function (): void {
    $connection = GitProviderFake::connection($this->team, GitProviderKind::Gitea);
    $source = static fn (?int $id, GitProviderKind $provider): GitSource => GitSource::from(['repositoryId' => 7, 'fullName' => 'acme/web', 'installationId' => $id, 'provider' => $provider]);
    $builds = resolve(BuildTasks::class);

    expect($builds->privateNetwork($this->team->id, $source($connection->id, GitProviderKind::Gitea)))->toBeFalse();

    $connection->forceFill(['allow_private_network' => true])->save();
    $other = Team::factory()->create();

    expect($builds->privateNetwork($this->team->id, $source($connection->id, GitProviderKind::Gitea)))->toBeTrue()
        // Never another team's connection, never GitHub, never an unconnected remote.
        ->and($builds->privateNetwork($other->id, $source($connection->id, GitProviderKind::Gitea)))->toBeFalse()
        ->and($builds->privateNetwork($this->team->id, $source($connection->id, GitProviderKind::GitHub)))->toBeFalse()
        ->and($builds->privateNetwork($this->team->id, $source(null, GitProviderKind::Git)))->toBeFalse();
});

test('reusesFrom matches the image reuse rule', function (): void {
    expect(BuildCacheScope::Lasting->reusesFrom(BuildCacheScope::Lasting))->toBeTrue()
        ->and(BuildCacheScope::Lasting->reusesFrom(BuildCacheScope::Preview))->toBeFalse()
        ->and(BuildCacheScope::Lasting->reusesFrom(BuildCacheScope::Fork))->toBeFalse()
        ->and(BuildCacheScope::Preview->reusesFrom(BuildCacheScope::Lasting))->toBeTrue()
        ->and(BuildCacheScope::Preview->reusesFrom(BuildCacheScope::Preview))->toBeTrue()
        ->and(BuildCacheScope::Preview->reusesFrom(BuildCacheScope::Fork))->toBeFalse()
        ->and(BuildCacheScope::Fork->reusesFrom(BuildCacheScope::Preview))->toBeTrue()
        ->and(BuildCacheScope::Fork->reusesFrom(BuildCacheScope::Fork))->toBeFalse();
});

test('promoting a preview\'s image to production says it is rebuilt', function (): void {
    $preview = csEnvironment($this->project, 'pr-1', false);
    $built = csDeploy($preview, $this->web);
    $built->forceFill(['image' => '127.0.0.1:5000/apps/x@sha256:'.str_repeat('b', 64), 'status' => DeploymentStatus::Active->value])->save();
    $built->serviceInstance->forceFill(['active_deployment_id' => $built->id])->save();

    $comparison = resolve(PromotionComparison::class)->get($this->project, $preview, $this->production);

    expect($comparison->images)->toHaveCount(1)
        ->and($comparison->images[0]->sameInputs)->toBeFalse()
        ->and($comparison->images[0]->differences)->toContain('build trust');
});
