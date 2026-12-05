<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Server;
use App\Models\Team;
use App\Queries\TeamServerReadiness;
use Tests\Support\Projects;

/*
 * "This team has no server yet" (U06): New project and Projects know
 * whether the team has anywhere to deploy and whether the viewer may add a
 * server.
 */

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->developer = memberOf($this->team, TeamRole::Developer);
});

test('a team without servers has nowhere to deploy; owners may add one, developers may not', function (): void {
    $readiness = resolve(TeamServerReadiness::class);

    expect($readiness->for($this->team, $this->owner)->toArray())->toBe(['hasServer' => false, 'waitingForApproval' => 0, 'canAddServer' => true])
        ->and($readiness->for($this->team, $this->developer)->canAddServer)->toBeFalse();

    $this->actingAs($this->developer)->get(route('projects.import'))
        ->assertInertia(fn ($page) => $page
            ->where('serverReadiness.hasServer', false)
            ->where('serverReadiness.canAddServer', false));
});

test('waiting and revoked servers are not somewhere to deploy, an offline one is', function (): void {
    $readiness = resolve(TeamServerReadiness::class);
    Server::factory()->create(['team_id' => $this->team->id, 'status' => ServerStatus::PendingApproval]);
    Server::factory()->create(['team_id' => $this->team->id, 'status' => ServerStatus::Revoked, 'revoked_at' => now()]);

    expect($readiness->for($this->team, $this->owner)->toArray())->toBe(['hasServer' => false, 'waitingForApproval' => 1, 'canAddServer' => true]);

    Server::factory()->create(['team_id' => $this->team->id, 'status' => ServerStatus::Offline]);

    expect($readiness->for($this->team, $this->owner)->hasServer)->toBeTrue();

    // Another team's server doesn't count.
    $other = Team::factory()->create();
    Projects::server($other);

    expect($readiness->for($other, memberOf($other, TeamRole::Owner))->hasServer)->toBeTrue()
        ->and($readiness->for($this->team, $this->owner)->waitingForApproval)->toBe(1);
});
