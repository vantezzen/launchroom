<?php

declare(strict_types=1);

use App\Actions\Deployments\AdvanceDeployment;
use App\Actions\Deployments\ApplyFailureFix;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Deployments\FailureExplanationData;
use App\Data\Deployments\FailureFixData;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStatus;
use App\Enums\FailureFixAction;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\Deployment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Queries\FailureExplanations;
use App\Services\Deployments\Placer;
use Tests\Support\Projects;

/*
| The short gap (D118, docs/04 §8): an update starts the new version next to
| the old one, which needs memory for two copies. When the server has room
| for one copy only, the service's policy decides: ask (the failure card
| offers "Apply with a short gap"), allow (the old copy stops first), or
| never. Nothing stops when even one copy wouldn't fit.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    [$this->server] = Projects::server($this->team, memoryMb: 4096);
    sgFreeMemory($this->server, 3000);

    $project = Projects::create($this->team, 'shop');
    $web = Projects::image($project, 'web');
    $this->environment = $project->production()->sole();
    $this->instance = ServiceInstance::query()->where('service_id', $web->id)->sole();

    resolve(DeployEnvironment::class)->handle($this->environment, null, AuditActor::system());
    Projects::report($this->server);
    Projects::report($this->server);
    $this->live = $this->instance->refresh()->active_deployment_id;

    // Running and measured since.
    Placement::query()->update(['created_at' => now()->subMinutes(2)]);
});

/** The server's latest memory measurement: $availableMb really free right now. */
function sgFreeMemory(Server $server, int $availableMb): void
{
    $server->refresh()->forceFill([
        'host_status' => [
            'cpus' => 2, 'memoryMb' => 4096, 'diskTotalMb' => 0, 'diskFreeMb' => 0, 'daemonVersion' => '0.4.0',
            'health' => ['collectedAt' => now()->subSecond()->toIso8601String(), 'memory' => ['totalMb' => 4096, 'availableMb' => $availableMb]],
        ],
        'host_status_at' => now(),
    ])->save();
}

/** Applies a change that restarts web, with its short-gap policy. */
function sgApply(ServiceInstance $instance, string $policy = 'ask'): Deployment
{
    resolve(UpdateServiceSettings::class)->handle($instance->refresh(), UpdateServiceSettingsData::from(['deploy' => [...$instance->deploy->toArray(), 'drainSeconds' => 20, 'shortGap' => $policy]]));
    resolve(DeployEnvironment::class)->handle($instance->environment, null, AuditActor::system());

    return Deployment::query()->where('service_instance_id', $instance->id)->latest('id')->firstOrFail();
}

function sgExplain(Deployment $deployment): ?FailureExplanationData
{
    return resolve(FailureExplanations::class)->explain($deployment->refresh(), null);
}

test('with room for one copy the deployment stops and asks, and the old version keeps serving', function (): void {
    // 300 MB available minus 256 MB headroom: 44 MB, a copy needs 128 MB.
    sgFreeMemory($this->server, 300);
    $deployment = sgApply($this->instance);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_class)->toBe(DeploymentFailureClass::PlacementError)
        ->and($deployment->short_gap)->toBeFalse()
        ->and(Placement::query()->where('deployment_id', $this->live)->sole()->role)->toBe(WorkloadRole::Serving);

    $explanation = sgExplain($deployment);
    expect($explanation?->key)->toBe('short_gap')
        ->and($explanation?->action)->toBe(FailureFixAction::ShortGap)
        ->and($explanation?->title)->toBe("{$this->server->name} has room for one copy")
        ->and($explanation?->docs)->toBe('troubleshooting/builds#not-enough-memory-to-start-the-new-version')
        ->and($explanation?->memory?->serverName)->toBe($this->server->name)
        ->and($explanation?->memory?->needMb)->toBe(128)
        ->and($explanation?->memory?->freeMb)->toBe(44);
});

test('apply with a short gap stops the old copy first and goes live', function (): void {
    sgFreeMemory($this->server, 300);
    $failed = sgApply($this->instance);
    $user = User::factory()->create();

    $retry = resolve(ApplyFailureFix::class)->handle($failed, new FailureFixData(FailureFixAction::ShortGap), $user, AuditActor::system());

    // The old copy drains at once and nothing new runs yet.
    expect($retry?->refresh()->short_gap)->toBeTrue()
        ->and($retry?->title)->toBe($failed->title)
        ->and($retry?->status)->toBe(DeploymentStatus::RollingOut)
        ->and($retry?->placements()->count())->toBe(0)
        ->and(Placement::query()->where('deployment_id', $this->live)->sole()->role)->toBe(WorkloadRole::Draining);

    // Stopped: the new copy is placed in its room, though the server hasn't measured again.
    Projects::report($this->server);
    expect($retry?->refresh()->placements()->count())->toBe(1);

    Projects::report($this->server);
    Projects::report($this->server);
    expect($retry?->refresh()->status)->toBe(DeploymentStatus::Active);
});

test('allow takes the short gap without asking', function (): void {
    sgFreeMemory($this->server, 300);
    $deployment = sgApply($this->instance, 'allow');

    expect($deployment->refresh()->status)->toBe(DeploymentStatus::RollingOut)
        ->and($deployment->short_gap)->toBeTrue()
        ->and(Placement::query()->where('deployment_id', $this->live)->sole()->role)->toBe(WorkloadRole::Draining);
});

test('never fails with what uses the memory, and the old version keeps serving', function (): void {
    sgFreeMemory($this->server, 300);
    $deployment = sgApply($this->instance, 'never');

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and(Placement::query()->where('deployment_id', $this->live)->sole()->role)->toBe(WorkloadRole::Serving);

    $explanation = sgExplain($deployment);
    expect($explanation?->key)->toBe('not_enough_memory')
        ->and($explanation?->action)->toBeNull()
        ->and($explanation?->memory?->serverId)->toBe($this->server->public_id);
});

test('when even one copy would not fit, nothing stops', function (): void {
    sgFreeMemory($this->server, 0);
    $deployment = sgApply($this->instance);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and(sgExplain($deployment)?->key)->toBe('not_enough_memory')
        ->and(Placement::query()->where('deployment_id', $this->live)->sole()->role)->toBe(WorkloadRole::Serving);
});

test('the short gap is only offered where it can help', function (): void {
    $placer = resolve(Placer::class);
    sgFreeMemory($this->server, 300);
    $deployment = sgApply($this->instance, 'never');
    $spec = $deployment->revision->spec->services[$this->instance->service->public_id];

    // A copy runs: room once it stops.
    expect($placer->shortGapPlan($deployment, $spec)?->serverIds)->toBe([$this->server->id]);

    // A staged deployment keeps the old copy serving.
    $deployment->forceFill(['hold_traffic' => true]);
    expect($placer->shortGapPlan($deployment, $spec))->toBeNull();
    $deployment->forceFill(['hold_traffic' => false]);

    // No room even then.
    sgFreeMemory($this->server, 0);
    expect($placer->shortGapPlan($deployment, $spec))->toBeNull();

    // Nothing of the set runs.
    sgFreeMemory($this->server, 300);
    Placement::query()->where('deployment_id', $this->live)->update(['role' => WorkloadRole::Draining->value]);
    expect($placer->shortGapPlan($deployment, $spec))->toBeNull();
});

test('a fix for a deployment that did not stop for memory is refused', function (): void {
    $deployment = sgApply($this->instance);

    expect(fn () => resolve(ApplyFailureFix::class)->handle($deployment, new FailureFixData(FailureFixAction::ShortGap), User::factory()->create(), AuditActor::system()))
        ->toThrow(DomainRuleViolation::class);
});

test('a database is deployed again on a full server: the memory it gives back counts', function (int $availableMb, DeploymentStatus $expected): void {
    $database = Projects::postgres($this->environment->project, 'db');
    $instance = ServiceInstance::query()->where('service_id', $database->id)->sole();
    resolve(DeployEnvironment::class)->handle($this->environment, null, AuditActor::system());

    for ($i = 0; $i < 3; $i++) {
        Projects::report($this->server);
    }

    $live = $instance->refresh()->active_deployment_id;
    expect($live)->not->toBeNull();
    Placement::query()->update(['created_at' => now()->subMinutes(2)]);

    sgFreeMemory($this->server, $availableMb);
    $deployment = resolve(RedeployService::class)->handle($instance, null, null, AuditActor::system());

    // Without room even then it isn't stopped at all.
    expect($deployment->refresh()->status)->toBe($expected === DeploymentStatus::Failed ? $expected : DeploymentStatus::RollingOut)
        ->and(Placement::query()->where('deployment_id', $live)->sole()->role)->toBe($expected === DeploymentStatus::Failed ? WorkloadRole::Serving : WorkloadRole::Draining);

    for ($i = 0; $i < 4; $i++) {
        Projects::report($this->server);
    }

    expect($deployment->refresh()->status)->toBe($expected);
})->with([
    'room for one copy' => [300, DeploymentStatus::Active],
    'no room for one copy' => [200, DeploymentStatus::Failed],
]);

it('waits for the next measurement when only services that started moments ago take the room', function (): void {
    // Room for one more by its share; the first copy started after the measurement.
    sgFreeMemory($this->server, 256 + 200);
    $first = Projects::image($this->environment->project, 'one');
    $second = Projects::image($this->environment->project, 'two');
    resolve(DeployEnvironment::class)->handle($this->environment->refresh(), null, AuditActor::system());

    $of = static fn (Service $service): Deployment => ServiceInstance::query()->where('service_id', $service->id)->sole()->deployments()->latest('id')->firstOrFail();

    expect($of($first)->placements()->count())->toBe(1)
        ->and($of($second)->status)->toBe(DeploymentStatus::RollingOut)
        ->and($of($second)->placements()->count())->toBe(0);

    // Measured once the first has run for a while: it uses next to nothing.
    Placement::query()->update(['phase' => WorkloadPhase::Healthy->value]);
    $this->travel(40)->seconds();
    sgFreeMemory($this->server, 256 + 195);
    resolve(AdvanceDeployment::class)->handle($of($second)->id);

    expect($of($second)->placements()->count())->toBe(1);
});

it('fails after the wait when the room never shows', function (): void {
    sgFreeMemory($this->server, 256 + 200);
    $first = Projects::image($this->environment->project, 'one');
    $second = Projects::image($this->environment->project, 'two');
    resolve(DeployEnvironment::class)->handle($this->environment->refresh(), null, AuditActor::system());
    $waiting = ServiceInstance::query()->where('service_id', $second->id)->sole()->deployments()->latest('id')->firstOrFail();

    $this->travel(301)->seconds();
    sgFreeMemory($this->server, 256 + 20);
    resolve(AdvanceDeployment::class)->handle($waiting->id);

    expect($waiting->refresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($waiting->failure_message)->toContain('enough free memory');
});
