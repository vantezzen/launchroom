<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Http\Controllers\StagedChanges\StagedChangesController;
use App\Models\Deployment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| The review before Apply (U33, U02, D122): one verb in the toast, the
| broken reference's service to link to, and the short gap said before
| Apply instead of after a failed deploy.
*/

beforeEach(fn () => Projects::useTestKek());

test('the apply toast counts changes in the words table', function (): void {
    expect(StagedChangesController::appliedMessage(1, 1, false))->toBe('Applying 1 change.')
        ->and(StagedChangesController::appliedMessage(3, 2, false))->toBe('Applying 3 changes.')
        ->and(StagedChangesController::appliedMessage(2, 0, false))->toBe('Applied 2 changes. No service needed a restart.')
        ->and(StagedChangesController::appliedMessage(0, 3, true))->toBe('Deploying 3 services.');

    $world = DeploymentUi::make();
    $world->variable('GREETING', 'hello');

    $this->actingAs($world->member(TeamRole::Developer))
        ->post(route('staged-changes.deploy', $world->envArgs()), ['stay' => true])
        ->assertRedirect();

    expect(session('inertia.flash_data.toast'))->toBe(['type' => 'success', 'message' => 'Applying 1 change.']);
});

test('the review names the service whose reference is broken', function (): void {
    $world = DeploymentUi::make();
    $world->variable('BROKEN', '${{nowhere.KEY}}');

    $this->actingAs($world->member(TeamRole::Developer))
        ->getJson(route('staged-changes.summary', [...$world->envArgs(), 'blockers' => 1]))
        ->assertOk()
        ->assertJsonPath('blockerServiceId', $world->web->public_id);
});

/** A team whose one server has room for one more copy of web only after the running one stops. */
function arTight(): array
{
    $team = Team::factory()->create();
    [$server] = Projects::server($team, memoryMb: 4096);
    $project = Projects::create($team, 'shop');
    $web = Projects::image($project, 'web');
    $environment = $project->production()->sole();
    $instance = ServiceInstance::query()->where('service_id', $web->id)->sole();

    resolve(DeployEnvironment::class)->handle($environment, null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);
    Placement::query()->update(['created_at' => now()->subMinutes(2)]);

    // 300 MB available minus 256 MB headroom: 44 MB, a copy needs 128 MB.
    $server->refresh()->forceFill([
        'host_status' => [
            'cpus' => 2, 'memoryMb' => 4096, 'diskTotalMb' => 0, 'diskFreeMb' => 0, 'daemonVersion' => '0.4.0',
            'health' => ['collectedAt' => now()->subSecond()->toIso8601String(), 'memory' => ['totalMb' => 4096, 'availableMb' => 300]],
        ],
        'host_status_at' => now(),
    ])->save();

    $user = memberOf($team, TeamRole::Developer);

    return [$server, $project, $environment, $instance, $web, $user];
}

/** Stages a change that restarts web, with its short-gap policy. */
function arStage(ServiceInstance $instance, string $policy = 'ask'): void
{
    resolve(UpdateServiceSettings::class)->handle($instance->refresh(), UpdateServiceSettingsData::from(['deploy' => [...$instance->deploy->toArray(), 'drainSeconds' => 20, 'shortGap' => $policy]]));
}

test('the review says when an update fits only with a short gap, and Apply with a short gap takes it', function (): void {
    /** @var Server $server */
    [$server, $project, $environment, $instance, $web, $user] = arTight();
    arStage($instance);
    $args = ['project' => $project->public_id, 'environment' => $environment->public_id];

    // The pill's cheap summary leaves it out.
    expect($this->actingAs($user)->getJson(route('staged-changes.summary', $args))->json('shortGaps'))->toBe([]);

    $this->actingAs($user)
        ->getJson(route('staged-changes.summary', [...$args, 'blockers' => 1]))
        ->assertOk()
        ->assertJsonPath('shortGaps.0.serviceId', $web->public_id)
        ->assertJsonPath('shortGaps.0.name', 'web')
        ->assertJsonPath('shortGaps.0.serverName', $server->name)
        ->assertJsonPath('shortGaps.0.allowed', false);

    $this->actingAs($user)
        ->post(route('staged-changes.deploy', $args), ['stay' => true, 'shortGap' => [$web->public_id, 'svc_not_in_this_environment']])
        ->assertRedirect();

    $deployment = Deployment::query()->where('service_instance_id', $instance->id)->latest('id')->firstOrFail();
    expect($deployment->short_gap)->toBeTrue()
        ->and($deployment->status)->not->toBe(DeploymentStatus::Failed);
});

test('no short gap is mentioned where the update fits or its policy is never', function (): void {
    [, $project, $environment, $instance, , $user] = arTight();
    arStage($instance, 'never');
    $args = ['project' => $project->public_id, 'environment' => $environment->public_id, 'blockers' => 1];

    expect($this->actingAs($user)->getJson(route('staged-changes.summary', $args))->json('shortGaps'))->toBe([]);

    $world = DeploymentUi::make();
    $world->variable('GREETING', 'hello');

    expect($this->actingAs($world->member(TeamRole::Developer))->getJson(route('staged-changes.summary', [...$world->envArgs(), 'blockers' => 1]))->json('shortGaps'))->toBe([]);
});
