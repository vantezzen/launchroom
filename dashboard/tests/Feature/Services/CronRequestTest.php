<?php

declare(strict_types=1);

use App\Actions\Crons\RecordCronRequestRun;
use App\Actions\Daemons\CompleteTask;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\MarkServerSeen;
use App\Actions\Servers\MarkStaleServers;
use App\Actions\Servers\RecordWorkloadRuns;
use App\Actions\Servers\RescheduleDeadServers;
use App\Actions\Services\CreateService;
use App\Actions\Services\UpdateServiceSettings;
use App\Actions\Variables\CreateVariable;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Protocol\V1\WorkloadEvent;
use App\Data\Services\CreateServiceData;
use App\Data\Services\ScalingSettings;
use App\Data\Services\UpdateServiceSettingsData;
use App\Data\Variables\VariableInput;
use App\Enums\ApiAbility;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\ServerRole;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Enums\WorkloadRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Queries\CronRunHistory;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Http;
use Tests\Support\Api;
use Tests\Support\GitFixtures;
use Tests\Support\Projects;

// A cron that requests a path on its app (D139).

/**
 * @param  array<string, mixed>  $request
 */
function requestSchedule(ServiceInstance $instance, array $request): void
{
    resolve(UpdateServiceSettings::class)->handle($instance, UpdateServiceSettingsData::validateAndCreate(['deploy' => [
        ...$instance->deploy->toArray(),
        'schedule' => ['cron' => '*/5 * * * *', 'timeZone' => 'Europe/Berlin', 'timeoutSeconds' => 300, 'request' => $request],
    ]]));
}

function deployCronProject(object $test): void
{
    resolve(DeployEnvironment::class)->handle($test->production, null, AuditActor::system());
    $lease = resolve(LeaseTasks::class)->handle($test->server->refresh(), LeaseRequest::from(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 16, 'types' => ['build']]));
    $task = DaemonTask::query()->where('public_id', $lease[0]->id)->sole();
    resolve(CompleteTask::class)->handle($test->server, $task, TaskCompletion::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt, 'outcome' => 'succeeded',
        'build' => [
            'image' => '127.0.0.1:5000/apps/'.strtolower($test->api->public_id).'@sha256:'.str_repeat('d', 64), 'durationMs' => 42000,
            'summary' => ['builder' => 'railpack', 'builderReason' => 'preset', 'railpackVersion' => '0.42.0', 'provider' => 'node', 'port' => 3000],
            'secretsHash' => str_repeat('e', 64), 'attestations' => ['sbom', 'provenance'],
        ],
    ]));

    for ($i = 0; $i < 4; $i++) {
        Projects::report($test->server);
    }
}

beforeEach(function (): void {
    Projects::useTestKek();
    config(['launchroom.git.plain_sources' => true, 'launchroom.git.insecure_hosts' => ['git-fixtures']]);
    GitFixtures::resolve();
    Http::fake(['http://git-fixtures:8080/*' => static fn (): PromiseInterface => GitFixtures::advertise('4015b57a143aec5156fd1444a017a32137a3fd0f', 'main')]);

    $this->team = Team::factory()->create();
    [$this->server, $this->keypair] = Projects::server($this->team);
    $this->server->forceFill(['daemon_features' => ['commandRuns', 'cronSchedule', 'cronTimeout', 'cronRequest', 'probeHost']])->save();
    $this->project = Projects::create($this->team, 'shop');
    $this->production = $this->project->production()->sole();
    $this->api = resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => 'api', 'kind' => ServiceKind::App,
        'source' => ['type' => 'git', 'provider' => 'git', 'repositoryId' => 0, 'fullName' => 'fixtures/node-hello', 'cloneUrl' => 'http://git-fixtures:8080/node-hello.git', 'branch' => 'main'],
    ]), null, AuditActor::system());
    $this->cron = resolve(CreateService::class)->handle($this->project, CreateServiceData::from(['name' => 'cleanup', 'kind' => ServiceKind::Cron, 'parentServiceId' => $this->api->public_id]), null, AuditActor::system());
    $this->instance = ServiceInstance::query()->where('service_id', $this->cron->id)->where('environment_id', $this->production->id)->sole();
    resolve(CreateVariable::class)->handle($this->project, $this->api, VariableInput::from([
        'key' => 'CRON_SECRET', 'value' => 'itest-cron-secret', 'type' => VariableType::Secret,
        'targets' => [['environmentId' => $this->production->public_id]],
    ]), null, AuditActor::system());
    requestSchedule($this->instance, ['path' => '/api/cron/cleanup?all=1', 'method' => 'POST', 'headers' => [
        ['name' => 'Authorization', 'value' => 'Bearer ${CRON_SECRET}'],
        ['name' => 'X-Region', 'value' => 'eu'],
    ]]);
});

function cronRequestDeployment(object $test): Deployment
{
    return Deployment::query()->whereHas('serviceInstance', static fn (Builder $query) => $query->where('service_id', $test->cron->id))->latest('id')->firstOrFail();
}

test('a request-path cron reaches its app’s server as a cron request with sealed headers, not as a container', function (): void {
    deployCronProject($this);

    $deployment = cronRequestDeployment($this);
    $state = Projects::nodeState($this->server);
    $cron = collect($state['cronRequests'] ?? [])->firstWhere('deployment', $deployment->public_id);

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::Active)
        ->and(collect($state['workloads'])->firstWhere('deployment', $deployment->public_id))->toBeNull()
        ->and($cron)->not->toBeNull()
        ->and($cron['service'])->toBe($this->cron->public_id)
        ->and($cron['target'])->toBe($this->api->public_id)
        ->and($cron['environment'])->toBe($this->production->public_id)
        ->and($cron['method'])->toBe('POST')
        ->and($cron['path'])->toBe('/api/cron/cleanup?all=1')
        ->and($cron['schedule'])->toBe(['cron' => '*/5 * * * *', 'timeZone' => 'Europe/Berlin', 'timeoutSeconds' => 300])
        ->and(json_encode($state))->not->toContain('itest-cron-secret');

    $plaintext = sodium_crypto_box_seal_open((string) base64_decode((string) $cron['headers']['sealed'], true), $this->keypair);
    $document = json_decode((string) $plaintext, true);

    expect($document)->toBe([
        'serverId' => $this->server->public_id,
        'workloadId' => $cron['id'],
        'headers' => ['Authorization' => 'Bearer itest-cron-secret', 'X-Region' => 'eu'],
    ]);
});

test('a server without cronRequest gets no such cron, and the deployment says the server needs an update', function (): void {
    $this->server->forceFill(['daemon_features' => ['commandRuns', 'cronSchedule', 'cronTimeout']])->save();
    deployCronProject($this);

    $deployment = cronRequestDeployment($this)->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and((string) $deployment->failure_message)->toContain('older version of launchroom')
        ->and(Projects::nodeState($this->server)['cronRequests'] ?? [])->toBe([]);
});

test('the request is checked like launchroomd checks it', function (array $request, string $field): void {
    $this->actingAs(memberOf($this->team, TeamRole::Owner));

    try {
        requestSchedule($this->instance, $request);
        $this->fail('The request was accepted.');
    } catch (DomainRuleViolation $e) {
        expect($e->field)->toBe("deploy.schedule.request.{$field}");
    }
})->with([
    'another host' => [['path' => '//evil.example/x'], 'path'],
    'no slash' => [['path' => 'api/cron'], 'path'],
    'a header launchroom sets' => [['path' => '/x', 'headers' => [['name' => 'Host', 'value' => 'evil.example']]], 'headers.0.name'],
    'two lines' => [['path' => '/x', 'headers' => [['name' => 'X-A', 'value' => "a\r\nX-B: b"]]], 'headers.0.value'],
]);

test('scheduled runs record the app’s answer; a 500 fails the run', function (): void {
    deployCronProject($this);
    $workload = Placement::query()->where('deployment_id', cronRequestDeployment($this)->id)->sole()->workload_id;
    $event = fn (int $seq, string $kind, string $at, array $extra = []): WorkloadEvent => WorkloadEvent::from(['seq' => $seq, 'workload' => $workload, 'at' => $at, 'kind' => $kind, ...$extra]);

    resolve(RecordWorkloadRuns::class)->handle($this->server, [
        $event(1, 'started', '2026-12-06T10:00:01Z'),
        $event(2, 'exited', '2026-12-06T10:00:01Z', ['exitCode' => 0, 'request' => ['status' => 200, 'durationMs' => 140, 'body' => '{"deleted":12}']]),
        $event(3, 'started', '2026-12-06T10:05:01Z'),
        $event(4, 'exited', '2026-12-06T10:05:03Z', ['exitCode' => 1, 'request' => ['status' => 500, 'durationMs' => 2300, 'body' => 'boom itest-cron-secret']]),
        $event(5, 'started', '2026-12-06T10:10:01Z'),
        $event(6, 'stopped', '2026-12-06T10:15:01Z', ['reason' => 'timed_out', 'request' => ['durationMs' => 300000, 'error' => 'no answer within 5m0s']]),
    ]);

    $history = resolve(CronRunHistory::class)->for($this->instance);

    expect($history)->toHaveCount(3)
        ->and($history[0]->timedOut)->toBeTrue()
        ->and($history[0]->requestError)->toBe('no answer within 5m0s')
        ->and($history[1]->failed)->toBeTrue()
        ->and($history[1]->statusCode)->toBe(500)
        ->and($history[1]->exitMeaning)->toBe('the app answered 500')
        // The snippet is masked like a log line before it is stored.
        ->and($history[1]->response)->toBe('boom ***')
        ->and($history[2]->failed)->toBeFalse()
        ->and($history[2]->statusCode)->toBe(200)
        ->and($history[2]->durationMs)->toBe(140)
        ->and($history[2]->response)->toBe('{"deleted":12}');
});

test('Run now sends a cron_request task for the live placement and records its answer', function (): void {
    deployCronProject($this);
    $placement = Placement::query()->where('deployment_id', cronRequestDeployment($this)->id)->sole();

    $response = $this->actingAs(memberOf($this->team, TeamRole::Owner))
        ->postJson("/commands/p/{$this->project->public_id}/{$this->production->public_id}/s/{$this->cron->public_id}/cron-request")
        ->assertCreated()
        ->assertJsonPath('run.running', true);

    $task = DaemonTask::query()->where('public_id', $response->json('task'))->sole();

    expect($task->type)->toBe(DaemonTaskType::CronRequest)
        ->and($task->server_id)->toBe($this->server->id)
        ->and($task->spec->workload)->toBe($placement->workload_id);

    // A second Run now while it goes is refused.
    $this->postJson("/commands/p/{$this->project->public_id}/{$this->production->public_id}/s/{$this->cron->public_id}/cron-request")->assertConflict();

    $task->forceFill(['status' => DaemonTaskStatus::Succeeded, 'result' => ['cronRequest' => ['startedAt' => '2026-12-06T10:00:00Z', 'status' => 204, 'durationMs' => 80]]])->save();
    resolve(RecordCronRequestRun::class)->handle($task->refresh());

    $this->getJson("/commands/p/{$this->project->public_id}/{$this->production->public_id}/s/{$this->cron->public_id}/cron-request/{$task->public_id}")
        ->assertOk()
        ->assertJsonPath('run.running', false)
        ->assertJsonPath('run.failed', false)
        ->assertJsonPath('run.manual', true)
        ->assertJsonPath('run.statusCode', 204)
        ->assertJsonPath('run.durationMs', 80);
});

test('Run now that the server refused says why', function (): void {
    deployCronProject($this);

    $response = $this->actingAs(memberOf($this->team, TeamRole::Owner))
        ->postJson("/commands/p/{$this->project->public_id}/{$this->production->public_id}/s/{$this->cron->public_id}/cron-request")
        ->assertCreated();
    $task = DaemonTask::query()->where('public_id', $response->json('task'))->sole();
    $task->forceFill(['status' => DaemonTaskStatus::Failed, 'error' => 'the previous run is still going', 'finished_at' => now()])->save();
    resolve(RecordCronRequestRun::class)->handle($task->refresh());

    $run = resolve(CronRunHistory::class)->forTask($this->instance, $task->public_id);

    expect($run?->failed)->toBeTrue()
        ->and($run?->exitMeaning)->toBe('the previous run is still going');
});

test('Run now follows the Console permission and stays in the team', function (): void {
    deployCronProject($this);
    $url = "/commands/p/{$this->project->public_id}/{$this->production->public_id}/s/{$this->cron->public_id}/cron-request";

    $this->actingAs(memberOf($this->team, TeamRole::Viewer))->postJson($url)->assertForbidden();
    $this->actingAs(memberOf($this->team, TeamRole::Developer))->postJson($url)->assertForbidden();
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->postJson($url)->assertNotFound();
});

test('Run now through the API needs the run ability and follows the run', function (): void {
    deployCronProject($this);
    $owner = memberOf($this->team, TeamRole::Owner);
    $path = "environments/{$this->production->public_id}/services/{$this->cron->public_id}/cron-request-runs";

    Api::call('POST', $path, Api::token($owner, $this->team, [ApiAbility::Read, ApiAbility::Deploy]))
        ->assertForbidden()
        ->assertJsonPath('error.ability', 'run');

    $plain = Api::token($owner, $this->team, [ApiAbility::Read, ApiAbility::Run]);
    $created = Api::call('POST', $path, $plain)
        ->assertCreated()
        ->assertJsonPath('data.run.running', true)
        ->assertJsonPath('data.run.manual', true);

    $task = DaemonTask::query()->where('public_id', $created->json('data.task'))->sole();
    $task->forceFill(['status' => DaemonTaskStatus::Succeeded, 'result' => ['cronRequest' => ['startedAt' => '2026-12-06T10:00:00Z', 'status' => 204, 'durationMs' => 80]]])->save();
    resolve(RecordCronRequestRun::class)->handle($task->refresh());

    Api::get("{$path}/{$task->public_id}", $plain)
        ->assertOk()
        ->assertJsonPath('data.run.running', false)
        ->assertJsonPath('data.run.statusCode', 204);
    Api::get("{$path}/tsk_".str_repeat('0', 26), $plain)->assertNotFound();

    // A developer without the Console grant can't; neither can another team.
    Api::call('POST', $path, Api::rawToken(memberOf($this->team, TeamRole::Developer), $this->team, ['read', 'run']))->assertForbidden();
    $stranger = Team::factory()->create();
    Api::call('POST', $path, Api::token(memberOf($stranger, TeamRole::Owner), $stranger, [ApiAbility::Read, ApiAbility::Run]))->assertNotFound();
});

test('a request-path cron has no command to run, and the command endpoint says where Run now is', function (): void {
    deployCronProject($this);
    $plain = Api::token(memberOf($this->team, TeamRole::Owner), $this->team, [ApiAbility::Read, ApiAbility::Run]);

    $response = Api::call('POST', "environments/{$this->production->public_id}/services/{$this->cron->public_id}/command-runs", $plain, ['scheduled' => true])
        ->assertStatus(422);

    expect($response->json('error.fields.scheduled.0'))->toContain('cron-request-runs');
});

test('a request-path cron follows its app to another server in the same render', function (): void {
    deployCronProject($this);
    $before = Placement::query()->where('deployment_id', cronRequestDeployment($this)->id)->sole();
    expect($before->server_id)->toBe($this->server->id);

    [$other] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.9');
    $other->forceFill(['daemon_features' => ['commandRuns', 'cronSchedule', 'cronTimeout', 'cronRequest', 'probeHost']])->save();
    $app = ServiceInstance::query()->where('service_id', $this->api->id)->where('environment_id', $this->production->id)->sole();
    resolve(UpdateServiceSettings::class)->handle($app, UpdateServiceSettingsData::from(['scaling' => new ScalingSettings(allowServers: [$other->public_id])]));
    resolve(DeployEnvironment::class)->handle($this->production, null, AuditActor::system());

    for ($i = 0; $i < 8; $i++) {
        Projects::report($this->server->refresh());
        Projects::report($other->refresh());
    }

    $apiDeployment = Deployment::query()->where('service_instance_id', $app->id)->latest('id')->firstOrFail();
    $after = Placement::query()->where('service_instance_id', $this->instance->id)->where('role', WorkloadRole::Serving->value)->sole();
    $cronOn = static fn (Server $server): array => collect(Projects::nodeState($server)['cronRequests'] ?? [])->pluck('id')->all();

    expect($apiDeployment->status)->toBe(DeploymentStatus::Active)
        ->and(Placement::query()->where('deployment_id', $apiDeployment->id)->pluck('server_id')->all())->toBe([$other->id])
        ->and($after->server_id)->toBe($other->id)
        ->and($after->workload_id)->not->toBe($before->workload_id)
        ->and($cronOn($other))->toBe([$after->workload_id])
        ->and($cronOn($this->server))->toBe([]);

    // Run now goes to the server where the app now serves.
    $response = $this->actingAs(memberOf($this->team, TeamRole::Owner))
        ->postJson("/commands/p/{$this->project->public_id}/{$this->production->public_id}/s/{$this->cron->public_id}/cron-request")
        ->assertCreated();

    expect(DaemonTask::query()->where('public_id', $response->json('task'))->sole()->server_id)->toBe($other->id);
});

test('a request-path cron on a dead server follows its app’s replica to a healthy one', function (): void {
    deployCronProject($this);
    $app = ServiceInstance::query()->where('service_id', $this->api->id)->where('environment_id', $this->production->id)->sole();
    $before = Placement::query()->where('service_instance_id', $this->instance->id)->where('role', WorkloadRole::Serving->value)->sole();
    expect($before->server_id)->toBe($this->server->id);

    [$other] = Projects::server($this->team, [ServerRole::Edge, ServerRole::Runtime], ip: '203.0.113.9');
    $other->forceFill(['daemon_features' => ['commandRuns', 'cronSchedule', 'cronTimeout', 'cronRequest', 'probeHost']])->save();

    // The first server dies: the app's replica moves to `other`, the cron with it.
    resolve(RescheduleDeadServers::class)->handle();
    $this->travel(100)->seconds();
    resolve(MarkServerSeen::class)->handle($other->refresh());
    resolve(MarkStaleServers::class)->handle();
    resolve(RescheduleDeadServers::class)->handle();

    $after = Placement::query()->where('service_instance_id', $this->instance->id)->where('role', WorkloadRole::Serving->value)->sole();

    expect(Placement::query()->where('service_instance_id', $app->id)->where('role', WorkloadRole::Serving->value)->pluck('server_id')->all())->toBe([$other->id])
        ->and($after->server_id)->toBe($other->id)
        ->and($after->workload_id)->not->toBe($before->workload_id)
        ->and(collect(Projects::nodeState($other)['cronRequests'] ?? [])->pluck('id')->all())->toBe([$after->workload_id])
        ->and(collect(Projects::nodeState($this->server)['cronRequests'] ?? [])->pluck('id')->all())->toBe([]);
});
