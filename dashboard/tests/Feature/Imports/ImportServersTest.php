<?php

declare(strict_types=1);

use App\Enums\ServerRole;
use App\Models\Team;
use App\Queries\Imports\ImportServers;
use Tests\Support\Projects;

test('the fit check sees the team’s app servers with their room and platform', function (): void {
    $team = Team::factory()->create();
    [$server] = Projects::server($team, memoryMb: 4096);
    Projects::server($team, roles: [ServerRole::Build], ip: '203.0.113.8');
    Projects::server(Team::factory()->create(), ip: '203.0.113.9');

    $servers = resolve(ImportServers::class)->for($team);

    expect($servers)->toHaveCount(1)
        ->and($servers[0]->id)->toBe($server->public_id)
        ->and($servers[0]->platform)->toBe('linux/arm64')
        ->and($servers[0]->freeMemoryMb)->toBeLessThanOrEqual(4096)
        ->and($servers[0]->freeMemoryMb)->toBeGreaterThan(0);
});
