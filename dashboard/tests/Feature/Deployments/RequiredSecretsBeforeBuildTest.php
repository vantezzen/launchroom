<?php

declare(strict_types=1);

use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\ProvideRequiredSecrets;
use App\Actions\Deployments\RedeployService;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Services\CreateServiceData;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentStepName;
use App\Enums\FailureFixAction;
use App\Enums\ServiceKind;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Models\Variable;
use App\Queries\FailureExplanations;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;

/*
| Required secrets before the build (D118): once a build said the app needs
| RAILS_MASTER_KEY, the next deployment without it stops in seconds instead
| of after another build, and "Save and deploy" on its failure card saves
| the value as a secret and deploys.
*/

const RS_SHA = '4015b57a143aec5156fd1444a017a32137a3fd0f';

beforeEach(function (): void {
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::resolve();
    Http::fake(['http://git-fixtures:8080/*' => static fn (): PromiseInterface => GitFixtures::advertise(RS_SHA, 'main')]);

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    [$this->server] = Projects::server($this->team);
    $this->project = Projects::create($this->team, 'shop');
    $this->production = $this->project->production()->sole();
    $this->web = resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => 'web',
        'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/rails', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
    $this->instance = ServiceInstance::query()->where('service_id', $this->web->id)->sole();
});

/** Completes every pending build task with a Rails summary that needs RAILS_MASTER_KEY. */
function rsBuild(Server $server, Service $app): int
{
    $tasks = resolve(LeaseTasks::class)->handle($server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 16, 'types' => ['build']]));

    foreach ($tasks as $leased) {
        $task = DaemonTask::query()->where('public_id', $leased->id)->sole();
        resolve(CompleteTask::class)->handle($server, $task, TaskCompletion::validateAndCreate([
            'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt,
            'outcome' => 'succeeded',
            'build' => [
                'image' => '127.0.0.1:5000/apps/'.strtolower($app->public_id).'@sha256:'.str_repeat('d', 64),
                'durationMs' => 221000,
                'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'railpackVersion' => '0.42.0', 'provider' => 'ruby', 'framework' => 'rails', 'port' => 3000,
                    'requiredSecrets' => [['name' => 'RAILS_MASTER_KEY', 'reason' => 'the contents of config/master.key']]],
                'secretsHash' => str_repeat('e', 64),
                'attestations' => ['sbom', 'provenance'],
            ],
        ]));
    }

    return count($tasks);
}

function rsLatest(ServiceInstance $instance): Deployment
{
    return Deployment::query()->where('service_instance_id', $instance->id)->latest('id')->firstOrFail();
}

test('a secret the last build asked for stops the next deployment before it builds', function (): void {
    resolve(DeployEnvironment::class)->handle($this->production, null, AuditActor::system());
    expect(rsBuild($this->server, $this->web))->toBe(1);

    $first = rsLatest($this->instance);
    expect($first->status)->toBe(DeploymentStatus::Failed)
        ->and($first->title)->toBe('First deploy');

    resolve(RedeployService::class)->handle($this->instance, null, null, AuditActor::system());
    $second = rsLatest($this->instance);

    // No build task: it stopped in seconds.
    expect($second->status)->toBe(DeploymentStatus::Failed)
        ->and($second->failure_class)->toBe(DeploymentFailureClass::ConfigError)
        ->and($second->failure_message)->toBe('web needs RAILS_MASTER_KEY (the contents of config/master.key). Add it as a secret variable, then deploy again.')
        ->and(DaemonTask::query()->where('deployment_id', $second->id)->where('type', DaemonTaskType::Build->value)->exists())->toBeFalse()
        ->and($second->steps()->where('name', DeploymentStepName::Build->value)->sole()->meta['missingSecrets'])->toBe([['name' => 'RAILS_MASTER_KEY', 'reason' => 'the contents of config/master.key']]);

    $explanation = resolve(FailureExplanations::class)->explain($second, null);
    expect($explanation?->key)->toBe('missing_secret')
        ->and($explanation?->title)->toBe('RAILS_MASTER_KEY is missing')
        ->and($explanation?->action)->toBe(FailureFixAction::ProvideSecrets)
        ->and($explanation?->secrets[0]->name)->toBe('RAILS_MASTER_KEY')
        ->and($explanation?->docs)->toBe('troubleshooting/builds#a-secret-the-app-needs-is-missing');
});

test('save and deploy stores the secret and builds', function (): void {
    resolve(DeployEnvironment::class)->handle($this->production, null, AuditActor::system());
    rsBuild($this->server, $this->web);
    $failed = rsLatest($this->instance);

    $created = resolve(ProvideRequiredSecrets::class)->handle($failed, ['RAILS_MASTER_KEY' => str_repeat('a', 32)], $this->user, AuditActor::system());

    $variable = Variable::query()->where('service_id', $this->web->id)->where('key', 'RAILS_MASTER_KEY')->sole();
    expect($variable->type)->toBe(VariableType::Secret)
        ->and($created?->refresh()->status)->toBe(DeploymentStatus::Building)
        ->and($created?->title)->toBe('First deploy');
});

test('only the secrets the deployment asked for are accepted', function (): void {
    resolve(DeployEnvironment::class)->handle($this->production, null, AuditActor::system());
    rsBuild($this->server, $this->web);
    $failed = rsLatest($this->instance);

    expect(fn () => resolve(ProvideRequiredSecrets::class)->handle($failed, ['DATABASE_URL' => 'postgres://x'], $this->user, AuditActor::system()))
        ->toThrow(DomainRuleViolation::class)
        ->and(fn () => resolve(ProvideRequiredSecrets::class)->handle($failed, ['RAILS_MASTER_KEY' => '  '], $this->user, AuditActor::system()))
        ->toThrow(DomainRuleViolation::class);
});
