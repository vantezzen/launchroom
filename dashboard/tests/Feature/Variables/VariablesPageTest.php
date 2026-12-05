<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Data\Audit\AuditActor;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| The Variables page (U32, U02c, D122): variables that a failed deploy left
| behind say "Not live yet", and an app that uses none of its project's
| databases is offered the connection.
*/

beforeEach(fn () => Projects::useTestKek());

test('variables a failed deploy applied are not live yet, the running ones are', function (): void {
    $world = DeploymentUi::make();
    $world->variable('KEPT', 'same');
    $world->deploy();
    $world->variable('GREETING', 'hello');
    resolve(DeployEnvironment::class)->handle($world->production, null, AuditActor::system());

    $instance = ServiceInstance::query()->where('service_id', $world->web->id)->sole();
    Deployment::query()->where('service_instance_id', $instance->id)->latest('id')->firstOrFail()
        ->forceFill(['status' => DeploymentStatus::Failed])->save();

    $rows = collect($this->actingAs($world->member(TeamRole::Developer))
        ->getJson(route('variables.index', $world->serviceArgs()))
        ->assertOk()
        ->json('variables'))->keyBy('key');

    expect($rows['GREETING']['notLive'])->toBeTrue()
        ->and($rows['KEPT']['notLive'])->toBeFalse();
});

test('nothing is "not live" while the newest deploy succeeded', function (): void {
    $world = DeploymentUi::make();
    $world->variable('GREETING', 'hello');

    $rows = $this->actingAs($world->member(TeamRole::Developer))
        ->getJson(route('variables.index', $world->serviceArgs()))
        ->json('variables');

    expect(collect($rows)->pluck('notLive')->unique()->all())->toBe([false]);
});

test('an app without a database connection is offered the project’s databases', function (): void {
    $world = DeploymentUi::make();
    $team = $world->team;
    $project = Projects::create($team, 'blog');
    $web = Projects::image($project, 'web');
    $postgres = Projects::postgres($project);
    $member = $world->member(TeamRole::Developer);
    $args = ['project' => $project->public_id, 'environment' => $project->production()->sole()->public_id];

    $this->actingAs($member)
        ->getJson(route('variables.index', [...$args, 'service' => $web->public_id]))
        ->assertOk()
        ->assertJsonPath('databases.0.id', $postgres->public_id)
        ->assertJsonPath('databases.0.name', $postgres->name);

    // Connected (shop's web) or a database itself: nothing to offer.
    expect($this->actingAs($member)->getJson(route('variables.index', $world->serviceArgs()))->json('databases'))->toBe([])
        ->and($this->actingAs($member)->getJson(route('variables.index', [...$args, 'service' => $postgres->public_id]))->json('databases'))->toBe([]);
});
