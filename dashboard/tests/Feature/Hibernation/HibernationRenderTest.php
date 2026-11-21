<?php

declare(strict_types=1);

use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\HibernationGroupSpec;
use App\Data\Protocol\V1\NodeState;
use App\Data\Protocol\V1\SystemContainer;
use App\Data\Protocol\V1\SystemSpec;
use App\Data\Protocol\V1\TailscaleSpec;
use App\Data\Services\CreateServiceData;
use App\Enums\Hibernation\HibernationBlocker;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\Mesh\MeshMode;
use App\Enums\ServerRole;
use App\Enums\ServiceKind;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Placement;
use App\Models\Previews\Preview;
use App\Models\Previews\PreviewSettings;
use App\Models\Project;
use App\Models\Server;
use App\Services\Hibernation\HibernationEligibility;
use App\Services\NodeStates\FeatureGate;
use App\Services\NodeStates\NodeStateValidator;
use Carbon\CarbonImmutable;
use Tests\Support\Hibernation;
use Tests\Support\PreviewFlow;
use Tests\Support\Projects;

/*
| docs/24 §4.1, §5: NodeState.hibernation. A preview hibernates as one
| group in wake stages (databases first), a lasting service with
| hibernation on as its own group; anything that can't hibernate is left
| out, and servers without the feature get nothing.
*/
/**
 * A project with web → postgres and a worker of web, production live, a
 * preview of it running on one edge that can hibernate.
 *
 * @return array{0: Server, 1: Project, 2: Environment}
 */
function hibernatingPreview(bool $worker = false): array
{
    PreviewFlow::setUp();
    [, $server, , $project, , , $web] = PreviewFlow::project();

    if ($worker) {
        resolve(CreateService::class)->handle($project, CreateServiceData::from(['name' => 'queue', 'kind' => ServiceKind::Worker, 'parentServiceId' => $web->public_id, 'startCommand' => ['node', 'worker.js']]), null, AuditActor::system());
    }

    Hibernation::supports($server);
    PreviewFlow::event($project);
    PreviewFlow::run($server);
    $environment = Environment::query()->whereKey(Preview::query()->sole()->environment_id)->sole();

    return [$server->refresh(), $project, $environment];
}

/**
 * @param  array<string, mixed>  $document
 * @return array<string, int> service name => stage
 */
function stagesByName(array $document, Environment $environment): array
{
    $group = collect($document['hibernation']['groups'] ?? [])->firstWhere('key', $environment->public_id);
    $names = $environment->project->services()->pluck('name', 'public_id');

    return collect($group['members'] ?? [])->mapWithKeys(static fn (array $member): array => [$names[$member['service']] => $member['stage']])->sortKeys()->all();
}

test('a preview hibernates as one group: databases first, then what needs them', function (): void {
    [$server, , $environment] = hibernatingPreview(worker: true);

    $document = Hibernation::render($server);
    $group = collect($document['hibernation']['groups'])->firstWhere('key', $environment->public_id);

    expect($group['environment'])->toBe($environment->public_id)
        ->and($group['idleAfter'])->toBe('30m')
        ->and($group['wakeScreen'])->toBeTrue()
        ->and(stagesByName($document, $environment))->toBe(['postgres' => 0, 'queue' => 1, 'web' => 1])
        ->and($server->refresh()->render_error)->toBeNull()
        ->and(resolve(NodeStateValidator::class)->problems(Projects::latestDocument($server)))->toBe([]);
});

test('the project setting and the preview opt-out leave previews awake', function (): void {
    [$server, $project, $environment] = hibernatingPreview();

    PreviewSettings::query()->where('project_id', $project->id)->update(['hibernation_enabled' => false]);
    expect(Hibernation::render($server))->not->toHaveKey('hibernation');

    PreviewSettings::query()->where('project_id', $project->id)->update(['hibernation_enabled' => true, 'hibernation_idle_minutes' => 60, 'hibernation_mode' => 'hold']);
    $group = Hibernation::render($server)['hibernation']['groups'][0];
    expect($group['idleAfter'])->toBe('1h')->and($group)->not->toHaveKey('wakeScreen');

    $environment->forceFill(['hibernation' => 'off'])->save();
    expect(Hibernation::render($server))->not->toHaveKey('hibernation');
});

test('a preview whose domains several edges serve does not hibernate, and says why', function (): void {
    [$server, $project, $environment] = hibernatingPreview();
    [$edge] = Projects::server($project->team, [ServerRole::Edge], ip: '203.0.113.9');
    Hibernation::supports($edge);

    expect(resolve(HibernationEligibility::class)->forPreview($environment)?->code)->toBe(HibernationBlocker::SeveralEdges)
        ->and(resolve(HibernationEligibility::class)->forPreview($environment)?->text)->toBe('This preview’s domains are served by 2 servers. Hibernation works when one server serves them.')
        ->and(Hibernation::render($server))->not->toHaveKey('hibernation');
});

test('a preview still published on the mesh says why it stays awake', function (): void {
    [$server, $project, $environment] = hibernatingPreview();
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now(), 'mesh_mode' => MeshMode::Embedded])->save();
    $server->forceFill(['mesh_ip' => '100.64.0.1'])->save();

    expect(resolve(HibernationEligibility::class)->forPreview($environment))->toBeNull();

    // A port from when the team had a second edge stays with the placement (AllocateMeshPorts).
    $placement = Placement::query()->whereIn('service_instance_id', $environment->serviceInstances()->select('id'))->with('serviceInstance.service')->get()
        ->first(fn (Placement $placement): bool => $placement->serviceInstance->service->name === 'web');
    $placement?->forceFill(['mesh_port' => 31000])->save();
    $reason = resolve(HibernationEligibility::class)->forPreview($environment);

    expect($reason?->code)->toBe(HibernationBlocker::PrivateConsumers)
        ->and($reason?->text)->toEndWith('That traffic doesn’t pass the domain, so it couldn’t wake web. Redeploy once it runs on one server only.')
        ->and(Hibernation::render($server))->not->toHaveKey('hibernation');
});

test('a lasting service still published on the mesh is blocked with the network check', function (): void {
    $world = Hibernation::world();
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now(), 'mesh_mode' => MeshMode::Embedded])->save();
    $world->server->forceFill(['mesh_ip' => '100.64.0.1'])->save();
    $instance = Hibernation::instance($world);
    $instance->forceFill(['hibernation_mode' => HibernationMode::WakeScreen])->save();
    Hibernation::placement($instance)->forceFill(['mesh_port' => 31000])->save();

    $check = resolve(HibernationEligibility::class)->forInstance($instance->refresh());
    $network = collect($check->checks)->firstWhere('kind', 'network');

    expect($check->general?->code)->toBe(HibernationBlocker::PrivateConsumers)
        ->and($network?->ok)->toBeFalse()
        ->and($check->allows(HibernationMode::WakeScreen))->toBeFalse()
        ->and(Hibernation::render($world->server))->not->toHaveKey('hibernation');
});

test('a lasting service with hibernation on is a group of its own', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);

    expect(Hibernation::render($world->server))->not->toHaveKey('hibernation');

    $instance->forceFill(['hibernation_mode' => HibernationMode::WakeScreen])->save();
    $groups = Hibernation::render($world->server)['hibernation']['groups'];

    expect($groups)->toBe([[
        'key' => $instance->public_id,
        'environment' => $world->production->public_id,
        'members' => [['service' => $world->web->public_id, 'stage' => 0]],
        'idleAfter' => '30m',
        'wakeScreen' => true,
    ]]);

    $instance->forceFill(['hibernation_mode' => HibernationMode::Hold, 'hibernation_idle_minutes' => 1440])->save();
    $group = Hibernation::render($world->server)['hibernation']['groups'][0];

    expect($group['idleAfter'])->toBe('24h')->and($group)->not->toHaveKey('wakeScreen');
});

test('a service that became ineligible is left out, so it wakes', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    $instance->forceFill(['hibernation_mode' => HibernationMode::WakeScreen])->save();
    expect(Hibernation::render($world->server))->toHaveKey('hibernation');

    Hibernation::schedulers($instance, [['library' => 'node-cron']]);

    expect(Hibernation::render($world->server))->not->toHaveKey('hibernation');
});

test('a server without the feature gets no hibernation field', function (): void {
    $world = Hibernation::world();
    Hibernation::instance($world)->forceFill(['hibernation_mode' => HibernationMode::WakeScreen])->save();
    Hibernation::supports($world->server, hibernation: false);

    expect(Hibernation::render($world->server))->not->toHaveKey('hibernation');

    $state = static fn (): NodeState => new NodeState($world->server->public_id, 1, CarbonImmutable::now(), new SystemSpec(new SystemContainer(false), new SystemContainer(false), new TailscaleSpec(false)), hibernation: [new HibernationGroupSpec('sin_'.str_repeat('A', 26), 'env_'.str_repeat('B', 26), [['service' => 'svc_'.str_repeat('C', 26), 'stage' => 0]], 30)]);

    // downgrade() changes the document it gets.
    expect(FeatureGate::downgrade($state(), $world->server)->hibernation)->toBe([])
        ->and(FeatureGate::downgrade($state(), Hibernation::supports($world->server))->hibernation)->toHaveCount(1);
});

test('idle times are Go durations', function (int $minutes, string $duration): void {
    expect(new HibernationGroupSpec('sin_x', 'env_x', [], $minutes)->idleAfter())->toBe($duration);
})->with([[5, '5m'], [15, '15m'], [30, '30m'], [60, '1h'], [90, '90m'], [180, '3h'], [720, '12h'], [1440, '24h']]);
