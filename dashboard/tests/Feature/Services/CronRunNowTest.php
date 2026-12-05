<?php

declare(strict_types=1);

use App\Actions\Commands\FinishCommandRun;
use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\RecordWorkloadRuns;
use App\Actions\Servers\RenderNodeState;
use App\Actions\Services\CreateService;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Protocol\V1\WorkloadEvent;
use App\Data\Services\CreateServiceData;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\Commands\CommandRunStatus;
use App\Enums\DaemonTaskStatus;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Models\Commands\CommandRun;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Membership;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Queries\CronRunHistory;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;

// A cron's Run now and run timeouts (D131).

beforeEach(function (): void {
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::resolve();
    Http::fake(['http://git-fixtures:8080/*' => static fn (): PromiseInterface => GitFixtures::advertise('4015b57a143aec5156fd1444a017a32137a3fd0f', 'main')]);

    $this->team = Team::factory()->create();
    [$this->server] = Projects::server($this->team);
    $this->server->forceFill(['daemon_features' => ['commandRuns', 'releaseMounts', 'preparedVolumes', 'cronSchedule', 'cronTimeout']])->save();
    $this->project = Projects::create($this->team, 'shop');
    $this->production = $this->project->production()->sole();
    $this->api = resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => 'api', 'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
    $this->cron = resolve(CreateService::class)->handle($this->project, CreateServiceData::from(['name' => 'reports', 'kind' => ServiceKind::Cron, 'parentServiceId' => $this->api->public_id, 'startCommand' => ['php', 'artisan', 'reports:send']]), null, AuditActor::system());
    $this->instance = ServiceInstance::query()->where('service_id', $this->cron->id)->where('environment_id', $this->production->id)->sole();
    resolve(UpdateServiceSettings::class)->handle($this->instance, UpdateServiceSettingsData::from(['deploy' => [...$this->instance->deploy->toArray(), 'schedule' => ['cron' => '@daily', 'timeZone' => 'UTC', 'timeoutSeconds' => 900]]]));

    // Deploy: the app builds once, the cron takes its image, both go live.
    resolve(DeployEnvironment::class)->handle($this->production, null, AuditActor::system());
    $lease = resolve(LeaseTasks::class)->handle($this->server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 16, 'types' => ['build']]));
    $task = DaemonTask::query()->where('public_id', $lease[0]->id)->sole();
    resolve(CompleteTask::class)->handle($this->server, $task, TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt, 'outcome' => 'succeeded',
        'build' => [
            'image' => '127.0.0.1:5000/apps/'.strtolower($this->api->public_id).'@sha256:'.str_repeat('d', 64), 'durationMs' => 42000,
            'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'railpackVersion' => '0.42.0', 'provider' => 'node', 'port' => 3000],
            'secretsHash' => str_repeat('e', 64), 'attestations' => ['sbom', 'provenance'],
        ],
    ]));

    for ($i = 0; $i < 4; $i++) {
        Projects::report($this->server);
    }
});

function runNow(object $test, Service $service, TeamRole|User $who, array $body = ['scheduled' => true]): TestResponse
{
    $user = $who instanceof TeamRole ? memberOf($test->team, $who) : $who;

    return test()->actingAs($user)->postJson("/commands/p/{$test->project->public_id}/{$test->production->public_id}/s/{$service->public_id}", $body);
}

function cronDeployment(Service $service): Deployment
{
    return Deployment::query()->whereHas('serviceInstance', static fn (Builder $query) => $query->where('service_id', $service->id))->latest('id')->firstOrFail();
}

test('the schedule is stored expanded and reaches the server with its timeout; older servers get no timeout', function (bool $feature): void {
    if (! $feature) {
        $this->server->forceFill(['daemon_features' => ['cronSchedule']])->save();
        resolve(RenderNodeState::class)->handle($this->server->refresh());
    }

    expect($this->instance->refresh()->deploy->schedule?->cron)->toBe('0 0 * * *');

    $deployment = cronDeployment($this->cron);
    $workload = collect(Projects::nodeState($this->server)['workloads'])->firstWhere('deployment', $deployment->public_id);

    expect($workload['schedule'])->toBe($feature
        ? ['cron' => '0 0 * * *', 'timeZone' => 'UTC', 'timeoutSeconds' => 900]
        : ['cron' => '0 0 * * *', 'timeZone' => 'UTC']);
})->with(['server with cronTimeout' => true, 'older server' => false]);

test('a timeout outside 1 minute to 24 hours is refused', function (int $timeout): void {
    $this->actingAs(memberOf($this->team, TeamRole::Owner));

    expect(fn () => resolve(UpdateServiceSettings::class)->handle($this->instance, UpdateServiceSettingsData::validateAndCreate(['deploy' => [...$this->instance->deploy->toArray(), 'schedule' => ['cron' => '0 3 * * *', 'timeZone' => 'UTC', 'timeoutSeconds' => $timeout]]])))
        ->toThrow(ValidationException::class);
})->with([30, 86_401]);

test('Run now follows the Console permission', function (string $role, bool $grant, bool $allowed): void {
    $user = memberOf($this->team, TeamRole::from($role));

    if ($grant) {
        Membership::query()->where('team_id', $this->team->id)->where('user_id', $user->id)->update(['permissions' => json_encode(['containers.exec'])]);
    }

    runNow($this, $this->cron, $user->refresh())->assertStatus($allowed ? 201 : 403);
})->with([
    'owner' => ['owner', false, true],
    'admin' => ['admin', false, true],
    'developer' => ['developer', false, false],
    'developer with exec' => ['developer', true, true],
    'viewer' => ['viewer', false, false],
]);

test('other teams can’t run it', function (): void {
    runNow($this, $this->cron, memberOf(Team::factory()->create(), TeamRole::Owner))->assertNotFound();
});

test('Run now runs the cron’s own command with its timeout once and shows in its history', function (): void {
    $response = runNow($this, $this->cron, TeamRole::Owner)->assertCreated();
    $run = CommandRun::query()->where('public_id', $response->json('id'))->sole();
    $task = DaemonTask::query()->findOrFail($run->daemon_task_id);

    expect($run->argv)->toBe(['php', 'artisan', 'reports:send'])
        ->and($run->timeout_seconds)->toBe(900)
        ->and(array_merge((array) ($task->spec->command ?? []), (array) ($task->spec->args ?? [])))->toBe(['php', 'artisan', 'reports:send'])
        ->and($task->spec->timeout)->toBe('900s');

    $history = resolve(CronRunHistory::class)->for($this->instance);
    expect($history)->toHaveCount(1)
        ->and($history[0]->manual)->toBeTrue()
        ->and($history[0]->running)->toBeTrue()
        ->and($history[0]->commandRunId)->toBe($run->public_id);

    $task->forceFill(['status' => DaemonTaskStatus::Succeeded, 'result' => ['runOnce' => ['exitCode' => 3, 'durationMs' => 1200]]])->save();
    resolve(FinishCommandRun::class)->handle($task->refresh());

    $history = resolve(CronRunHistory::class)->for($this->instance);
    expect($run->refresh()->status)->toBe(CommandRunStatus::Failed)
        ->and($history[0]->running)->toBeFalse()
        ->and($history[0]->failed)->toBeTrue()
        ->and($history[0]->exitCode)->toBe(3);
});

test('Run now is for cron services only and refuses an argv beside it', function (): void {
    runNow($this, $this->api, TeamRole::Owner)->assertUnprocessable()->assertJsonPath('errors.scheduled.0', 'Only cron services have a scheduled command.');
    runNow($this, $this->cron, TeamRole::Owner, ['scheduled' => true, 'argv' => ['ls']])->assertUnprocessable();
    runNow($this, $this->cron, TeamRole::Owner, ['scheduled' => false])->assertUnprocessable();
});

test('a run launchroomd stopped after its timeout is recorded as timed out', function (): void {
    $placement = DB::table('placements')->where('service_instance_id', $this->instance->id)->first();
    expect($placement)->not->toBeNull();
    $workload = (string) $placement->workload_id;
    $event = fn (int $seq, string $kind, string $at, array $extra = []): WorkloadEvent => WorkloadEvent::from(['seq' => $seq, 'workload' => $workload, 'at' => $at, 'kind' => $kind, ...$extra]);

    resolve(RecordWorkloadRuns::class)->handle($this->server, [
        $event(1, 'started', '2026-11-22T00:00:01Z'),
        $event(2, 'exited', '2026-11-22T00:15:30Z', ['exitCode' => 143, 'signal' => 15, 'byLaunchroom' => true]),
        $event(3, 'stopped', '2026-11-22T00:15:31Z', ['reason' => 'timed_out']),
    ]);

    $history = resolve(CronRunHistory::class)->for($this->instance);
    expect($history)->toHaveCount(1)
        ->and($history[0]->timedOut)->toBeTrue()
        ->and($history[0]->failed)->toBeTrue()
        ->and($history[0]->exitMeaning)->toBe('it ran past its timeout');
});
