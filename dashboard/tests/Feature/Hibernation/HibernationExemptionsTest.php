<?php

declare(strict_types=1);

use App\Enums\EnvironmentKind;
use App\Enums\WorkloadPhase;
use App\Models\Placement;
use App\Models\Server;
use App\Scheduling\SchedulableServer;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Deployments\Placer;
use Tests\Support\DeploymentUi;
use Tests\Support\Hibernation;
use Tests\Support\Projects;

/*
| docs/24 §8.2, §10: hibernating placements stay. A lasting service keeps
| its room on the server (its memory comes back on the next request); a
| preview counts nothing. A hibernating database still serves its tasks.
*/

beforeEach(fn () => Projects::useTestKek());

function schedulable(DeploymentUi $world): SchedulableServer
{
    return collect(resolve(Placer::class)->servers($world->team->id))->firstWhere('id', $world->server->id);
}

function measured(Server $server, int $availableMb = 3000): void
{
    $server->forceFill(['host_status' => [
        'cpus' => 4, 'memoryMb' => 8192, 'diskTotalMb' => 0, 'diskFreeMb' => 0, 'daemonVersion' => '0.4.0',
        'health' => ['collectedAt' => now()->toIso8601String(), 'memory' => ['totalMb' => 8192, 'availableMb' => $availableMb]],
    ], 'host_status_at' => now()])->save();
}

test('a hibernating lasting service keeps its memory and leaves the server less available', function (): void {
    $world = Hibernation::world();
    measured($world->server);
    $placement = Hibernation::placement(Hibernation::instance($world));
    $placement->forceFill(['created_at' => now()->subHour()])->save(); // in the measurement
    $awake = schedulable($world);

    $placement->forceFill(['phase' => WorkloadPhase::Hibernating])->save();
    $asleep = schedulable($world);
    $need = config()->integer('launchroom.scheduling.replica_memory_mb');

    expect($asleep->allocatedMemoryMb)->toBe($awake->allocatedMemoryMb)
        ->and($asleep->limitMemoryMb)->toBe($awake->limitMemoryMb)
        ->and($asleep->availableMemoryMb)->toBe($awake->availableMemoryMb - min($placement->memory_mb, $need));
});

test('a hibernating preview counts nothing', function (): void {
    $world = Hibernation::world();
    measured($world->server);
    $placement = Hibernation::placement(Hibernation::instance($world));
    $placement->forceFill(['created_at' => now()->subHour()])->save(); // in the measurement
    $awake = schedulable($world);

    $world->production->forceFill(['kind' => EnvironmentKind::Preview])->save();
    $placement->forceFill(['phase' => WorkloadPhase::Hibernating])->save();
    $asleep = schedulable($world);

    expect($asleep->allocatedMemoryMb)->toBeLessThan($awake->allocatedMemoryMb)
        ->and($asleep->limitMemoryMb)->toBe($awake->limitMemoryMb - $placement->memory_mb)
        ->and($asleep->availableMemoryMb)->toBe($awake->availableMemoryMb);
});

test('a hibernating database still serves its tasks (they wake it)', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world, $world->postgres);
    Placement::query()->where('service_instance_id', $instance->id)->update(['phase' => WorkloadPhase::Hibernating->value]);

    expect(DatabaseWorkloads::servingPlacement($instance->refresh())?->service_instance_id)->toBe($instance->id);
});

test('a hibernating predecessor runs nothing', function (): void {
    expect(WorkloadPhase::Hibernating->runsNothing())->toBeTrue()
        ->and(WorkloadPhase::Hibernating->isStopped())->toBeFalse()
        ->and(WorkloadPhase::Healthy->runsNothing())->toBeFalse();
});
