<?php

declare(strict_types=1);

use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Services\CreateService;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Services\BuildSettings;
use App\Data\Services\CreateServiceData;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\ServerRole;
use App\Enums\ServiceKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use Illuminate\Validation\ValidationException;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;

/*
| Rebuild without cache and the build target (D132): a no-cache redeploy
| never reuses an image and asks launchroomd for a build without layer
| cache; a Dockerfile stage reaches BuilderSpec.target. Both need the
| buildOptions feature.
*/

const BO_SHA = '4015b57a143aec5156fd1444a017a32137a3fd0f';

beforeEach(function (): void {
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::fake(BO_SHA);
});

function boApp(Project $project): Service
{
    return resolve(CreateService::class)->handle($project, CreateServiceData::from([
        'name' => 'api',
        'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
}

function boBuildTask(Deployment $deployment): DaemonTask
{
    return DaemonTask::query()->where('deployment_id', $deployment->id)->where('type', DaemonTaskType::Build->value)->latest('id')->firstOrFail();
}

function boFinish(Server $server, DaemonTask $task, Service $app): void
{
    resolve(CompleteTask::class)->handle($server, $task->refresh(), TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt, 'outcome' => 'succeeded',
        'build' => ['image' => '127.0.0.1:5000/apps/'.strtolower($app->public_id).'@sha256:'.str_repeat('d', 64), 'durationMs' => 1000, 'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'railpackVersion' => '0.42.0', 'provider' => 'node', 'port' => 3000]],
    ]));
}

test('a redeploy without cache builds the same commit again with noCache instead of reusing its image', function (): void {
    $team = Team::factory()->create();
    [$server] = Projects::server($team, [ServerRole::Edge, ServerRole::Runtime, ServerRole::Build]);
    $project = Projects::create($team, 'shop');
    $app = boApp($project);
    $instance = $app->instances()->sole();

    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());
    $first = Deployment::query()->latest('id')->firstOrFail();
    $task = boBuildTask($first);
    expect(resolve(LeaseTasks::class)->handle($server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['build']])))->toHaveCount(1);
    boFinish($server, $task, $app);
    Projects::report($server);
    Projects::report($server);

    // No build server announces the feature: refused with the reason.
    expect(fn (): Deployment => resolve(RedeployService::class)->handle($instance->refresh(), $first, null, AuditActor::system(), noCache: true))
        ->toThrow(DomainRuleViolation::class, 'newer launchroom version');

    $server->forceFill(['daemon_features' => [DaemonFeature::BuildOptions->value]])->save();

    $fresh = resolve(RedeployService::class)->handle($instance->refresh(), $first, null, AuditActor::system(), noCache: true);
    $build = boBuildTask($fresh);

    expect($fresh->no_cache)->toBeTrue()
        ->and($build->spec->noCache ?? null)->toBeTrue()
        ->and($build->required_features)->toContain(DaemonFeature::BuildOptions->value);
});

test('an image service has no build cache to skip', function (): void {
    $team = Team::factory()->create();
    Projects::server($team);
    $project = Projects::create($team, 'shop');
    $web = Projects::image($project, 'web');
    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());

    expect(fn (): Deployment => resolve(RedeployService::class)->handle($web->instances()->sole(), null, null, AuditActor::system(), noCache: true))
        ->toThrow(DomainRuleViolation::class, 'Only services built from a repository');
});

test('a build stage reaches BuilderSpec.target for Dockerfile builds only', function (): void {
    $team = Team::factory()->create();
    Projects::server($team, [ServerRole::Edge, ServerRole::Runtime, ServerRole::Build]);
    $project = Projects::create($team, 'shop');
    $app = boApp($project);
    $instance = $app->instances()->sole();

    expect(fn (): mixed => BuildSettings::validateAndCreate(['builder' => 'dockerfile', 'target' => 'Not A Stage']))->toThrow(ValidationException::class);

    resolve(UpdateServiceSettings::class)->handle($instance, UpdateServiceSettingsData::from(['build' => new BuildSettings(builder: 'dockerfile', target: 'production')]));
    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());
    $task = boBuildTask(Deployment::query()->latest('id')->firstOrFail());

    expect($task->spec->builder->target ?? null)->toBe('production')
        ->and($task->required_features)->toContain(DaemonFeature::BuildOptions->value);
});
