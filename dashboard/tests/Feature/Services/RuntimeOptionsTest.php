<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\RenderNodeState;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Services\DeploySettings;
use App\Data\Services\ScalingSettings;
use App\Data\Services\TmpfsMount;
use App\Data\Services\UpdateServiceSettingsData;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Volume;
use App\Services\NodeStates\NodeStateValidator;
use App\Support\Services\RuntimeOptionRules;
use Tests\Support\Projects;

beforeEach(function (): void {
    Projects::useTestKek();
});

/**
 * @param  list<TmpfsMount>  $tmpfs
 */
function withRuntime(ServiceInstance $instance, ?int $shm = null, array $tmpfs = [], ?string $user = null, ?int $memoryMb = null): ServiceInstance
{
    return resolve(UpdateServiceSettings::class)->handle($instance, UpdateServiceSettingsData::from([
        'deploy' => new DeploySettings(port: $instance->deploy->port, shmSizeMb: $shm, tmpfs: $tmpfs, user: $user),
        ...($memoryMb === null ? [] : ['scaling' => new ScalingSettings(memoryMb: $memoryMb)]),
    ]));
}

test('shared memory, tmpfs and the user reach launchroomd only when it announces runtimeOptions (D130)', function (): void {
    $team = Team::factory()->create();
    [$server] = Projects::server($team);
    $project = Projects::create($team);
    $web = Projects::image($project, 'web');
    $instance = ServiceInstance::query()->where('service_id', $web->id)->sole();
    withRuntime($instance, 256, [new TmpfsMount('/tmp/cache', 64)], '1000:1000', 512);

    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);
    resolve(RenderNodeState::class)->handle($server);

    $workload = static fn (): array => collect(Projects::nodeState($server)['workloads'])->firstWhere('service', $web->public_id) ?? [];

    // An older launchroomd would refuse the unknown fields: rendered without them.
    expect($workload())->not->toBeEmpty()
        ->and($workload())->not->toHaveKeys(['shmSizeMb', 'tmpfs', 'user']);

    $server->forceFill(['daemon_features' => ['runtimeOptions']])->save();
    resolve(RenderNodeState::class)->handle($server);

    expect($workload()['shmSizeMb'] ?? null)->toBe(256)
        ->and($workload()['tmpfs'] ?? null)->toBe([['target' => '/tmp/cache', 'sizeMb' => 64]])
        ->and($workload()['user'] ?? null)->toBe('1000:1000')
        ->and(resolve(NodeStateValidator::class)->problems(Projects::latestDocument($server)))->toBe([]);
});

test('runtime options follow launchroomd’s floor on save: within the memory limit together, never on a volume', function (): void {
    $project = Projects::create(Team::factory()->create());
    $instance = ServiceInstance::query()->where('service_id', Projects::image($project, 'web')->id)->sole();
    Volume::query()->create(['team_id' => $instance->team_id, 'service_instance_id' => $instance->id, 'mount_path' => '/data']);
    $database = ServiceInstance::query()->where('service_id', Projects::postgres($project)->id)->sole();

    expect(fn (): ServiceInstance => withRuntime($instance, 300, [new TmpfsMount('/tmp', 300)], memoryMb: 512))->toThrow(DomainRuleViolation::class, 'add up to 600 MB')
        ->and(fn (): ServiceInstance => withRuntime($instance, 1024, memoryMb: 512))->toThrow(DomainRuleViolation::class, 'use 1 to 512 MB')
        ->and(fn (): ServiceInstance => withRuntime($instance, tmpfs: [new TmpfsMount('/data/cache', 16)]))->toThrow(DomainRuleViolation::class, 'overlaps the volume at /data')
        ->and(fn (): ServiceInstance => withRuntime($instance, tmpfs: [new TmpfsMount('/proc/x', 16)]))->toThrow(DomainRuleViolation::class, 'Docker and the kernel')
        ->and(fn (): ServiceInstance => withRuntime($instance, user: 'root; rm'))->toThrow(DomainRuleViolation::class)
        ->and(fn (): ServiceInstance => withRuntime($database, user: 'postgres'))->toThrow(DomainRuleViolation::class, 'Managed databases')
        ->and(withRuntime($database, 256)->deploy->shmSizeMb)->toBe(256)
        ->and(withRuntime($instance, 128, [new TmpfsMount('/tmp', 64)], 'node', 512)->deploy->user)->toBe('node');

    // Lowering the memory below what they use is refused on the memory field.
    expect(fn (): ServiceInstance => resolve(UpdateServiceSettings::class)->handle($instance->refresh(), UpdateServiceSettingsData::from(['scaling' => new ScalingSettings(memoryMb: 128)])))
        ->toThrow(DomainRuleViolation::class, 'more than the memory limit of 128 MB');
});

test('the rules mirror launchroomd: shm alone may use the whole limit, duplicates and forbidden paths are refused', function (): void {
    expect(RuntimeOptionRules::errors(512, [], null, 512))->toBe([])
        ->and(RuntimeOptionRules::errors(null, [new TmpfsMount('/a', 8), new TmpfsMount('/a', 8)], null, 512))->toHaveKey('tmpfs')
        ->and(RuntimeOptionRules::errors(null, [new TmpfsMount('/dev/shm2', 8)], null, 512))->toHaveKey('tmpfs')
        ->and(RuntimeOptionRules::errors(null, [new TmpfsMount('/a/../b', 8)], null, 512))->toHaveKey('tmpfs')
        ->and(RuntimeOptionRules::errors(null, [], '12345678901', 512))->toHaveKey('user')
        ->and(RuntimeOptionRules::errors(null, array_fill(0, 9, new TmpfsMount('/x', 1)), null, 512))->toHaveKey('tmpfs');
});
