<?php

declare(strict_types=1);

use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Deployments\DeploymentPlanData;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Services\CreateServiceData;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\ServerRole;
use App\Enums\ServiceKind;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Services\Builds\BuildDurations;
use App\Services\Builds\BuildTasks;
use Illuminate\Support\Facades\DB;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;

/*
| The order waiting builds are leased in: created + expected duration, the
| expected duration learned from the service's own successful builds.
*/

beforeEach(function (): void {
    $this->freezeSecond();
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::fake('4015b57a143aec5156fd1444a017a32137a3fd0f');

    $this->team = Team::factory()->create();
    [$this->server] = Projects::server($this->team);
    $this->project = Projects::create($this->team);
    $this->instance = bordApp($this->project)->instances()->sole();
});

function bordApp(Project $project, string $name = 'api'): Service
{
    return resolve(CreateService::class)->handle($project, CreateServiceData::from([
        'name' => $name,
        'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
}

/** A finished deployment of the service with this build plan. */
function bordBuilt(ServiceInstance $instance, ?DeploymentPlanData $plan, DeploymentStatus $status = DeploymentStatus::Superseded): void
{
    $deployment = Deployment::query()->create([
        'team_id' => $instance->team_id, 'service_instance_id' => $instance->id, 'environment_id' => $instance->environment_id,
        'trigger' => DeploymentTrigger::Manual, 'queued_at' => now(),
    ]);
    $deployment->forceFill(['status' => $status, 'plan' => $plan])->save();
}

/** A real build task whose lease can be sealed, waiting with this estimate. */
function bordWaiting(object $test, ?int $expectedSeconds, ?DeploymentTrigger $trigger = null): DaemonTask
{
    $deployment = Deployment::query()->create([
        'team_id' => $test->team->id, 'service_instance_id' => $test->instance->id, 'environment_id' => $test->instance->environment_id,
        'trigger' => $trigger ?? DeploymentTrigger::Manual, 'queued_at' => now(),
    ]);

    return DaemonTask::query()->create([
        'team_id' => $test->team->id, 'type' => DaemonTaskType::Build, 'required_role' => ServerRole::Build, 'deployment_id' => $deployment->id,
        'spec' => bordSpec(), 'timeout_seconds' => 600, 'max_attempts' => 1, 'expected_seconds' => $expectedSeconds,
    ]);
}

function bordSpec(): stdClass
{
    return (object) [
        'service' => 'svc_01J9Z8X7W6V5T4S3R2Q1P0N9M8', 'environment' => 'env_01J9Z8X7W6V5T4S3R2Q1P0N9M8',
        'repo' => (object) ['provider' => 'git', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'sha' => '4015b57a143aec5156fd1444a017a32137a3fd0f'],
        'builder' => (object) ['kind' => 'railpack'], 'platform' => 'linux/arm64', 'cacheKey' => 'svc_01J9Z8X7W6V5T4S3R2Q1P0N9M8',
        'image' => '127.0.0.1:5000/apps/svc_01j9z8x7w6v5t4s3r2q1p0n9m8:test',
    ];
}

/**
 * @param  list<string>  $types
 * @return list<string> the leased tasks' ids, in order
 */
function bordLease(object $test, int $max = 1, array $types = ['build']): array
{
    $tasks = resolve(LeaseTasks::class)->handle($test->server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => $max, 'types' => $types]));

    return array_column($tasks, 'id');
}

test('a short build passes a long one that waits', function (): void {
    $long = bordWaiting($this, 600);
    $this->travel(20)->seconds();
    $short = bordWaiting($this, 35);

    expect(bordLease($this))->toBe([$short->public_id])
        ->and(bordLease($this))->toBe([$long->public_id]);
});

test('a long build is passed only until it has waited as long as it is expected to take', function (): void {
    $long = bordWaiting($this, 600);

    $this->travel(560)->seconds();
    $before = bordWaiting($this, 35);
    $this->travel(41)->seconds();
    $after = bordWaiting($this, 1);

    expect(bordLease($this, 3))->toBe([$before->public_id, $long->public_id, $after->public_id]);
});

test('builds expected to be done at the same time keep their order', function (): void {
    $tasks = [bordWaiting($this, 60), bordWaiting($this, 60), bordWaiting($this, 60)];

    expect(bordLease($this, 3))->toBe(array_column($tasks, 'public_id'));
});

test('a build without history counts as the default', function (): void {
    $longer = bordWaiting($this, BuildDurations::DEFAULT_SECONDS + 1);
    $unknown = bordWaiting($this, null);
    $shorter = bordWaiting($this, BuildDurations::DEFAULT_SECONDS - 1);

    expect(bordLease($this, 3))->toBe([$shorter->public_id, $unknown->public_id, $longer->public_id]);
});

test('security rebuilds stay last, however short they are and however long they waited', function (): void {
    $security = bordWaiting($this, 5, DeploymentTrigger::SecurityUpdate);
    $this->travel(2)->hours();
    $long = bordWaiting($this, 3600);

    expect(bordLease($this, 2))->toBe([$long->public_id, $security->public_id]);
});

test('a request that mixes builds with other types keeps the order of creation', function (): void {
    $long = bordWaiting($this, 600);
    $logs = DaemonTask::query()->create([
        'team_id' => $this->team->id, 'type' => DaemonTaskType::Logs, 'timeout_seconds' => 60,
        'spec' => (object) ['workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', 'tail' => 100, 'follow' => false],
    ]);
    $short = bordWaiting($this, 35);

    expect(bordLease($this, 3, ['build', 'logs']))->toBe([$long->public_id, $logs->public_id, $short->public_id]);
});

test('the estimate is the median of the last five builds that succeeded', function (): void {
    $durations = resolve(BuildDurations::class);
    $service = $this->instance->service_id;
    expect($durations->expectedSeconds($service))->toBeNull();

    // The first build has no cache: the next one counts more.
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_1', durationMs: 900_000));
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_2', durationMs: 40_100));
    expect($durations->expectedSeconds($service))->toBe(41);

    foreach ([30, 50, 60, 70] as $i => $seconds) {
        bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_'.($i + 3), durationMs: $seconds * 1000));
    }

    // 40.1, 30, 50, 60, 70: the first build is out.
    expect($durations->expectedSeconds($service))->toBe(50);
});

test('failed builds and images that run again don’t change the estimate', function (): void {
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_1', durationMs: 40_000));
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_2', durationMs: 50_000));
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_3', durationMs: 200_000));

    // Restarts carry the plan of the build along; a failed build has no duration; a cancelled one no plan.
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_3', durationMs: 200_000));
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_3', durationMs: 200_000, reusedFrom: 'dep_x'));
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_4'), DeploymentStatus::Failed);
    bordBuilt($this->instance, null, DeploymentStatus::Cancelled);

    // Another service's builds don't count.
    bordBuilt(bordApp($this->project, 'web')->instances()->sole(), new DeploymentPlanData(task: 'tsk_5', durationMs: 1000));

    expect(resolve(BuildDurations::class)->expectedSeconds($this->instance->service_id))->toBe(50);
});

test('the estimate never exceeds the build timeout', function (): void {
    bordBuilt($this->instance, new DeploymentPlanData(task: 'tsk_1', durationMs: PHP_INT_MAX));

    expect(resolve(BuildDurations::class)->expectedSeconds($this->instance->service_id))->toBe(config()->integer('launchroom.builds.timeout_seconds'));
});

test('a finished build sets the estimate of the service’s next build task, and the lease reads no history', function (): void {
    resolve(DeployEnvironment::class)->handle($this->project->production()->sole(), null, AuditActor::system());
    $first = DaemonTask::query()->where('type', DaemonTaskType::Build->value)->sole();
    expect($first->expected_seconds)->toBeNull()
        ->and(bordLease($this))->toBe([$first->public_id]);

    resolve(CompleteTask::class)->handle($this->server, $first->refresh(), TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => 1, 'outcome' => 'succeeded',
        'build' => ['image' => '127.0.0.1:5000/apps/'.strtolower($this->instance->service->public_id).'@sha256:'.str_repeat('d', 64), 'durationMs' => 34_600, 'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'railpackVersion' => '0.42.0', 'provider' => 'node', 'port' => 3000]],
    ]));

    $deployment = Deployment::query()->sole();
    $spec = $deployment->revision->spec;
    $service = $spec->service($this->instance->service->public_id);
    $next = resolve(BuildTasks::class)->build($deployment, $spec, $service, $service->source(), $deployment->commit_sha);
    expect($next->expected_seconds)->toBe(35);

    $next->forceFill(['status' => 'succeeded'])->save();
    DB::enableQueryLog();
    expect(bordLease($this))->toBe([]);
    // Expired leases, then one query for the tasks.
    expect(DB::getQueryLog())->toHaveCount(3);
});
