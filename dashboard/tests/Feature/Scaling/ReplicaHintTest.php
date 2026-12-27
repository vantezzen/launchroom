<?php

declare(strict_types=1);

use App\Actions\Scaling\EvaluateReplicaHints;
use App\Data\Attention\AttentionItemData;
use App\Data\Scaling\ReplicaHintFinding;
use App\Enums\ApiAbility;
use App\Enums\TeamRole;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Queries\CurrentEnvironmentSpec;
use App\Queries\TeamAttention;
use App\Support\Changes\SpecDiff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| The CPU-bound hint (D153, docs/15 §2.5): evaluated from the last hour of
| metrics, shown on the service panel and Analytics → Resources, Add a
| replica stages replicas + 1, Dismiss hides it for 30 days, Needs attention
| only after a day.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:30'));
});

function hintInstance(DeploymentUi $world, bool $postgres = false): ServiceInstance
{
    return ServiceInstance::query()->where('environment_id', $world->production->id)->where('service_id', ($postgres ? $world->postgres : $world->web)->id)->sole();
}

/**
 * An hour of metrics: replicas at $cores of their one-CPU limit, the
 * server at 30 % of its 4 cores, and requests whose p95 rises in the busy
 * 5-minute buckets (every other one).
 */
function busyHour(DeploymentUi $world, ServiceInstance $instance, float $cores = 0.95, bool $requests = true): void
{
    $placement = Placement::query()->where('service_instance_id', $instance->id)->where('deployment_id', $instance->active_deployment_id)->orderBy('slot')->firstOrFail();
    $now = now()->startOfMinute();
    $workloads = $servers = $traffic = [];

    for ($i = 0; $i < 60; $i++) {
        $at = $now->copy()->subMinutes(59 - $i);
        $busy = intdiv($i, 5) % 2 === 1;
        $workloads[] = ['workload_id' => $placement->workload_id, 'resolution' => 1, 'at' => $at, 'server_id' => $world->server->id, 'service_instance_id' => $instance->id, 'project_id' => $world->project->id, 'cpu_cores' => $cores, 'mem_mb' => 200];
        $servers[] = ['server_id' => $world->server->id, 'resolution' => 1, 'at' => $at, 'cpu_pct' => 30.0];
        $latency = array_fill(0, 15, 0);
        $latency[$busy ? 8 : 6] = $busy ? 120 : 60;
        $traffic[] = ['server_id' => $world->server->id, 'route_id' => 'rt_'.str_repeat('A', 26), 'resolution' => 1, 'at' => $at, 'service_instance_id' => $instance->id, 'project_id' => $world->project->id, 'requests' => $busy ? 120 : 60, 'status_2xx' => $busy ? 120 : 60, 'latency' => '{'.implode(',', $latency).'}'];
    }

    DB::table('workload_metric_samples')->insert($workloads);
    DB::table('server_metric_samples')->insert($servers);

    if ($requests) {
        DB::table('request_metric_samples')->insert($traffic);
    }
}

/** A deployed project whose web service could use another replica (evaluated). */
function hintedWorld(): array
{
    $world = DeploymentUi::make();
    $instance = hintInstance($world);
    busyHour($world, $instance);
    resolve(EvaluateReplicaHints::class)->handle();

    return [$world, $instance->refresh()];
}

test('a busy service gets a finding with its numbers, and evaluating again keeps when it started', function (): void {
    [$world, $instance] = hintedWorld();
    $finding = $instance->replica_hint;

    expect($finding)->toBeInstanceOf(ReplicaHintFinding::class)
        ->and($finding->cpuPct)->toBe(95)
        ->and($finding->replicas)->toBe(1)
        ->and($finding->server)->toBe($world->server->name)
        ->and($finding->requestsPerMinute)->toBe(90)
        ->and($finding->since)->toBe(now()->toIso8601String());

    $this->travel(10)->minutes();
    resolve(EvaluateReplicaHints::class)->handle();

    expect($instance->refresh()->replica_hint?->since)->toBe($finding->since)
        ->and($instance->replica_hint?->evaluatedAt)->toBe(now()->toIso8601String());
});

test('the finding clears once the service is no longer busy, after the grace for one quieter check', function (): void {
    [, $instance] = hintedWorld();
    $since = $instance->replica_hint?->since;

    DB::table('workload_metric_samples')->where('service_instance_id', $instance->id)->update(['cpu_cores' => 0.2]);

    // One quieter check inside the grace keeps the finding and when it started.
    $this->travel(10)->minutes();
    expect(resolve(EvaluateReplicaHints::class)->handle()['cleared'])->toBe(0)
        ->and($instance->refresh()->replica_hint?->since)->toBe($since);

    $this->travel(EvaluateReplicaHints::GRACE_MINUTES)->minutes();
    $result = resolve(EvaluateReplicaHints::class)->handle();

    expect($instance->refresh()->replica_hint)->toBeNull()
        ->and($result['cleared'])->toBe(1);
});

test('a missed check doesn\'t restart the clock when the hint holds again', function (): void {
    [$world, $instance] = hintedWorld();
    $since = $instance->replica_hint?->since;

    DB::table('workload_metric_samples')->where('service_instance_id', $instance->id)->update(['cpu_cores' => 0.2]);
    $this->travel(10)->minutes();
    resolve(EvaluateReplicaHints::class)->handle();

    DB::table('workload_metric_samples')->where('service_instance_id', $instance->id)->delete();
    DB::table('request_metric_samples')->delete();
    DB::table('server_metric_samples')->delete();
    busyHour($world, $instance);
    resolve(EvaluateReplicaHints::class)->handle();

    expect($instance->refresh()->replica_hint?->since)->toBe($since)
        ->and($instance->replica_hint?->evaluatedAt)->toBe(now()->toIso8601String());
});

test('stopping the service clears the finding at once', function (): void {
    [, $instance] = hintedWorld();

    $instance->forceFill(['stopped_at' => now()])->save();
    resolve(EvaluateReplicaHints::class)->handle();

    expect($instance->refresh()->replica_hint)->toBeNull();
});

test('nothing is found without the signs', function (string $case): void {
    $world = DeploymentUi::make();
    $instance = hintInstance($world);

    match ($case) {
        'idle' => busyHour($world, $instance, cores: 0.3),
        'no traffic' => busyHour($world, $instance, requests: false),
        'a volume' => (function () use ($world, $instance): void {
            Volume::query()->create(['team_id' => $world->team->id, 'service_instance_id' => $instance->id, 'mount_path' => '/uploads']);
            busyHour($world, $instance);
        })(),
        'sqlite' => (function () use ($world, $instance): void {
            $world->variable('DB_CONNECTION', 'sqlite');
            busyHour($world, $instance);
        })(),
        'stopped' => (function () use ($world, $instance): void {
            $instance->forceFill(['stopped_at' => now()])->save();
            busyHour($world, $instance);
        })(),
    };

    resolve(EvaluateReplicaHints::class)->handle();

    expect($instance->refresh()->replica_hint)->toBeNull();
})->with(['idle', 'no traffic', 'a volume', 'sqlite', 'stopped']);

test('a database is never suggested another replica', function (): void {
    $world = DeploymentUi::make();
    $postgres = hintInstance($world, postgres: true);
    busyHour($world, $postgres);

    resolve(EvaluateReplicaHints::class)->handle();

    expect($postgres->refresh()->replica_hint)->toBeNull();
});

test('the service panel shows the insight with its actions', function (): void {
    [$world] = hintedWorld();

    $this->actingAs($world->member(TeamRole::Developer))
        ->get(route('projects.services.show', $world->serviceArgs()))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('panel.replicaHint.title', 'web could use another replica')
            ->where('panel.replicaHint.detail', 'Its replica used 95% of its CPU over the last hour, and slow requests went from 98 ms to 488 ms as traffic rose. Another replica fits on '.$world->server->name.'.')
            ->where('panel.replicaHint.replicas', 1)
            ->where('panel.replicaHint.canAct', true));
});

test('a viewer sees the insight without its actions', function (): void {
    [$world] = hintedWorld();

    $this->actingAs($world->member(TeamRole::Viewer))
        ->get(route('projects.services.show', $world->serviceArgs()))
        ->assertInertia(fn ($page) => $page->where('panel.replicaHint.canAct', false));
});

test('Analytics → Resources lists the insights of the environment', function (): void {
    [$world] = hintedWorld();

    $this->actingAs($world->member(TeamRole::Developer))
        ->get(route('projects.resources-page', $world->envArgs()))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('replicaHints', 1)
            ->where('replicaHints.0.serviceId', $world->web->public_id));

    $this->actingAs($world->member(TeamRole::Developer))
        ->get(route('projects.analytics-page', $world->envArgs()))
        ->assertInertia(fn ($page) => $page->has('replicaHints', 0));
});

test('Add a replica stages one more replica and the insight steps aside', function (): void {
    [$world, $instance] = hintedWorld();
    $developer = $world->member(TeamRole::Developer);

    $this->actingAs($developer)
        ->post(route('projects.services.replica-hint.stage', $world->serviceArgs()))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $instance->refresh();
    $diff = SpecDiff::between($world->production->refresh()->lastAppliedRevision?->spec, resolve(CurrentEnvironmentSpec::class)->get($world->production));

    expect($instance->scaling->replicas)->toBe(2)
        ->and($diff->isEmpty())->toBeFalse();

    $this->actingAs($developer)
        ->get(route('projects.services.show', $world->serviceArgs()))
        ->assertInertia(fn ($page) => $page->where('panel.replicaHint', null));

    // A second click (a stale page) adds nothing.
    $this->actingAs($developer)
        ->post(route('projects.services.replica-hint.stage', $world->serviceArgs()))
        ->assertSessionHasErrors('replicas');

    expect($instance->refresh()->scaling->replicas)->toBe(2);
});

test('Dismiss hides the insight for 30 days', function (): void {
    [$world, $instance] = hintedWorld();
    $developer = $world->member(TeamRole::Developer);

    $this->actingAs($developer)
        ->post(route('projects.services.replica-hint.dismiss', $world->serviceArgs()))
        ->assertRedirect();

    expect($instance->refresh()->replica_hint_dismissed_at)->not->toBeNull();

    $this->actingAs($developer)
        ->get(route('projects.services.show', $world->serviceArgs()))
        ->assertInertia(fn ($page) => $page->where('panel.replicaHint', null));

    $this->travel(31)->days();
    // Still busy a month later: it shows again.
    busyHour($world, $instance);
    resolve(EvaluateReplicaHints::class)->handle();

    $this->actingAs($developer)
        ->get(route('projects.services.show', $world->serviceArgs()))
        ->assertInertia(fn ($page) => $page->where('panel.replicaHint.title', 'web could use another replica'));
});

test('only people who may change settings stage or dismiss, and only in their team', function (string $route): void {
    [$world, $instance] = hintedWorld();

    $this->actingAs($world->member(TeamRole::Viewer))
        ->post(route($route, $world->serviceArgs()))
        ->assertForbidden();

    $stranger = DeploymentUi::make(deploy: false)->member(TeamRole::Owner);
    $this->actingAs($stranger)
        ->post(route($route, $world->serviceArgs()))
        ->assertNotFound();

    expect($instance->refresh()->scaling->replicas)->toBe(1)
        ->and($instance->replica_hint_dismissed_at)->toBeNull();
})->with(['projects.services.replica-hint.stage', 'projects.services.replica-hint.dismiss']);

test('Needs attention lists it only once it has held for a day, and never after a dismissal', function (): void {
    [$world, $instance] = hintedWorld();
    $owner = $world->member(TeamRole::Owner);
    $rows = fn (): array => array_values(array_filter(
        resolve(TeamAttention::class)->for($world->team, $owner, []),
        static fn (AttentionItemData $item): bool => $item->kind === 'scaling',
    ));

    expect($rows())->toBe([]);

    $finding = $instance->replica_hint;
    $instance->forceFill(['replica_hint' => new ReplicaHintFinding(...[...$finding->toArray(), 'since' => now()->subHours(25)->toIso8601String()])])->save();

    expect($rows())->toHaveCount(1)
        ->and($rows()[0]->title)->toBe('web could use another replica')
        ->and($rows()[0]->detail)->toBe('CPU-bound for 1 day, and another replica fits.');

    $instance->forceFill(['replica_hint_dismissed_at' => now()])->save();

    expect($rows())->toBe([]);
});

test('the public API shows the hint on the service while the dashboard does', function (): void {
    [$world, $instance] = hintedWorld();
    $plain = Api::token($world->member(TeamRole::Viewer), $world->team, [ApiAbility::Read]);
    $url = "environments/{$world->production->public_id}/services/{$world->web->public_id}";

    Api::get($url, $plain)->assertOk()
        ->assertJsonPath('data.replicaHint.title', 'web could use another replica')
        ->assertJsonPath('data.replicaHint.replicas', 1)
        ->assertJsonPath('data.replicaHint.since', $instance->replica_hint?->since);

    $instance->forceFill(['replica_hint_dismissed_at' => now()])->save();

    Api::get($url, $plain)->assertOk()->assertJsonPath('data.replicaHint', null);
});
