<?php

declare(strict_types=1);

use App\Data\Protocol\V1\ServerTestResult;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Protocol\V1\TaskResult;
use App\Data\Protocol\V1\Tasks\ServerTestSpec;
use App\Data\Servers\HostFactsData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\HealthCheckState;
use App\Enums\MetricRange;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Team;
use App\Queries\ControlPlaneLoad;
use App\Queries\Metrics\HostSteal;
use App\Queries\ServerMetrics;
use App\Queries\ServerTests;
use App\Services\Tasks\DaemonTasks;
use App\Support\Servers\ServerTestReference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeDaemon;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| CPU steal, disk wait and "Test this server" (D168, docs/15 §2.6–2.7).
*/

beforeEach(function (): void {
    Projects::useTestKek();
    CarbonImmutable::setTestNow('2026-10-17 12:02:05');
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $seed = random_bytes(32);
    $keypair = sodium_crypto_box_keypair();
    $this->server = Server::factory()->withSigningSeed($seed)->online()->create([
        'team_id' => $this->team->id,
        'name' => 'fsn-1',
        'roles' => [ServerRole::Edge, ServerRole::Runtime, ServerRole::Build],
        'sealing_public_key' => 'x25519:'.base64_encode(sodium_crypto_box_publickey($keypair)),
        'facts' => new HostFactsData('host', 'linux', 'amd64', 4, 8192),
        'approved_at' => now()->subDay(),
    ]);
    $this->daemon = new FakeDaemon($seed)->as($this->server->public_id);
    $this->features = fn (DaemonFeature ...$features) => $this->server->forceFill(['daemon_features' => array_map(static fn (DaemonFeature $f): string => $f->value, $features)])->save();
});

afterEach(fn () => CarbonImmutable::setTestNow());

/**
 * One-minute host rows for the last `$minutes` minutes.
 *
 * @param  array<string, mixed>  $values
 */
function stealMinutes(Server $server, int $minutes, array $values): void
{
    $rows = [];

    for ($i = 1; $i <= $minutes; $i++) {
        $rows[] = ['server_id' => $server->id, 'resolution' => 1, 'at' => CarbonImmutable::now()->startOfMinute()->subMinutes($i)->toIso8601String(), 'cpu_pct' => 30.0, ...$values];
    }

    DB::table('server_metric_samples')->insert($rows);
}

/**
 * @param  array<array-key, mixed>  $value
 * @return array<array-key, mixed>
 */
function hostStealWithoutNulls(array $value): array
{
    $out = [];

    foreach ($value as $key => $item) {
        if ($item !== null) {
            $out[$key] = is_array($item) ? hostStealWithoutNulls($item) : $item;
        }
    }

    return $out;
}

function serverTestFixture(): ServerTestResult
{
    $completion = TaskCompletion::validateAndCreate(json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/task-completion.server-test.json'), true));

    return $completion->results->serverTest ?? throw new RuntimeException('no serverTest');
}

test('the Go steal fixture is stored with steal and disk wait apart from CPU', function (): void {
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.host-steal.json'), true);
    $fixture['serverId'] = $this->server->public_id;

    expect(ProtocolSchemas::errors('report', (string) json_encode($fixture)))->toBe([]);
    $this->daemon->send($this, 'POST', '/daemon/v1/reports', $fixture)->assertNoContent();

    $row = DB::table('server_metric_samples')->where('server_id', $this->server->id)->orderBy('at')->first();
    expect((float) $row->cpu_pct)->toBe(46.5)
        ->and((float) $row->steal_pct)->toBe(21.25)
        ->and((float) $row->iowait_pct)->toBe(3.5)
        ->and($this->server->refresh()->supportsDaemonFeature(DaemonFeature::HostSteal))->toBeTrue();

    $metrics = resolve(ServerMetrics::class)->server($this->server, MetricRange::Hour);
    expect(array_values(array_filter($metrics->host->stealPct, static fn (?float $v): bool => $v !== null)))->toBe([21.3, 0.0]);
});

test('an hour of steal at 10 % or more is sustained; less, or too few minutes, is not', function (): void {
    ($this->features)(DaemonFeature::HostSteal);
    $query = resolve(HostSteal::class);

    stealMinutes($this->server, 40, ['steal_pct' => 25.0, 'iowait_pct' => 2.0]);
    $short = $query->forServer($this->server);
    expect($short->sustained)->toBeFalse()->and($short->line)->toBeNull()->and($short->minutes)->toBe(40);

    DB::table('server_metric_samples')->delete();
    stealMinutes($this->server, 60, ['steal_pct' => 22.0, 'iowait_pct' => 2.0]);
    $steal = $query->forServer($this->server);
    expect($steal->sustained)->toBeTrue()
        ->and($steal->stealPct)->toBe(22.0)
        ->and($steal->line)->toBe('Other customers on its host take 22% of its CPU');

    DB::table('server_metric_samples')->delete();
    stealMinutes($this->server, 60, ['steal_pct' => 0.5]);
    expect($query->forServer($this->server)->line)->toBe('Gets its full CPU')
        ->and($query->forServer($this->server)->sustained)->toBeFalse();
});

test('a server without the feature has unknown steal, never a notice', function (): void {
    stealMinutes($this->server, 60, ['steal_pct' => 40.0]);
    $steal = resolve(HostSteal::class)->forServer($this->server);

    expect($steal->reported)->toBeFalse()->and($steal->sustained)->toBeFalse()->and($steal->line)->toBeNull();
});

test('the server page carries the steal notice data on Overview', function (): void {
    ($this->features)(DaemonFeature::HostSteal);
    stealMinutes($this->server, 60, ['steal_pct' => 15.0]);

    $this->actingAs($this->owner)->get("/servers/{$this->server->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('steal.sustained', true)->where('steal.stealPct', 15));
});

test('the control plane load notice leaves steal out', function (): void {
    $this->server->forceFill(['is_control_plane' => true])->save();
    stealMinutes($this->server, 5, ['cpu_pct' => 95.0, 'steal_pct' => 30.0]);
    expect(resolve(ControlPlaneLoad::class)->compute(CarbonImmutable::now()))->toBeNull();

    DB::table('server_metric_samples')->delete();
    stealMinutes($this->server, 5, ['cpu_pct' => 97.0, 'steal_pct' => 2.0]);
    expect(resolve(ControlPlaneLoad::class)->compute(CarbonImmutable::now())['cpu'] ?? null)->toBe(95.0);
});

test('"Test this server" creates one pinned task and answers the offer', function (): void {
    $url = "/servers/{$this->server->public_id}/test";
    $this->actingAs($this->owner)->post($url)->assertSessionHasErrors();
    expect(resolve(ServerTests::class)->for($this->server, true))->toBeNull();

    ($this->features)(DaemonFeature::ServerTest);
    expect(resolve(ServerTests::class)->for($this->server->refresh(), true)?->offer)->toBeTrue();

    $this->actingAs($this->owner)->post($url)->assertRedirect();
    $this->actingAs($this->owner)->post($url)->assertRedirect();

    $task = DaemonTask::query()->sole();
    expect($task->type)->toBe(DaemonTaskType::ServerTest)
        ->and($task->server_id)->toBe($this->server->id)
        ->and($task->pinned_to_server)->toBeTrue()
        ->and((array) $task->spec)->toBe([]);

    $test = resolve(ServerTests::class)->for($this->server->refresh(), true);
    expect($test?->offer)->toBeFalse()
        ->and($test?->task?->status)->toBe(DaemonTaskStatus::Pending)
        ->and($test?->report)->toBeNull();
});

test('only people who may change the server test it or dismiss the offer', function (): void {
    ($this->features)(DaemonFeature::ServerTest);
    $viewer = memberOf($this->team, TeamRole::Viewer);

    $this->actingAs($viewer)->post("/servers/{$this->server->public_id}/test")->assertForbidden();
    $this->actingAs($viewer)->post("/servers/{$this->server->public_id}/test/dismiss")->assertForbidden();
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->post("/servers/{$this->server->public_id}/test")->assertNotFound();
    expect(DaemonTask::query()->count())->toBe(0);

    expect(resolve(ServerTests::class)->for($this->server, false)?->canRun)->toBeFalse()
        ->and(resolve(ServerTests::class)->for($this->server, false)?->offer)->toBeFalse();

    $this->actingAs($this->owner)->post("/servers/{$this->server->public_id}/test/dismiss")->assertRedirect();
    expect($this->server->refresh()->server_test_dismissed_at)->not->toBeNull()
        ->and(resolve(ServerTests::class)->for($this->server, true)?->offer)->toBeFalse();
});

test('an offline server can\'t be tested', function (): void {
    ($this->features)(DaemonFeature::ServerTest);
    $this->server->forceFill(['status' => ServerStatus::Offline])->save();

    $this->actingAs($this->owner)->post("/servers/{$this->server->public_id}/test")->assertSessionHasErrors();
    expect(resolve(ServerTests::class)->for($this->server, true)?->unavailable)->toBe('Tests once fsn-1 is back online.');
});

test('a finished test shows in plain words against the reference', function (): void {
    ($this->features)(DaemonFeature::ServerTest);
    $task = resolve(DaemonTasks::class)->create($this->team->id, new ServerTestSpec, 300, pin: $this->server);
    $task->forceFill(['status' => DaemonTaskStatus::Succeeded, 'finished_at' => now(), 'result' => TaskResult::from(['serverTest' => serverTestFixture()->toArray()])])->save();

    $report = resolve(ServerTests::class)->for($this->server, true)?->report;

    expect($report?->headline)->toBe('Other customers on this host slow down its CPU')
        ->and($report?->state)->toBe(HealthCheckState::Warning)
        ->and($report?->testedAt)->toBe('2026-12-21T12:00:05+00:00')
        ->and(collect($report?->cpu)->pluck('key')->all())->toBe(['single', 'all', 'steal', 'steady'])
        ->and(collect($report?->disk)->pluck('key')->all())->toBe(['write', 'read', 'random', 'fsync']);
});

test('the reference words each measurement', function (): void {
    $fast = ServerTestResult::from([
        'startedAt' => '2026-12-21T12:00:00Z', 'durationMs' => 54_000, 'arch' => 'amd64',
        'cpu' => ['cores' => 4, 'singleMbps' => 160.0, 'allMbps' => 600.0, 'singleSpreadPct' => 4.0, 'stealPct' => 0.2],
        'disk' => ['writeMbps' => 1200.0, 'readMbps' => 2100.0, 'randomReadIops' => 14000.0, 'fsyncP50Ms' => 0.8, 'fsyncP99Ms' => 2.0],
    ]);
    $report = ServerTestReference::report($fast);
    $detail = collect([...$report->cpu, ...$report->disk])->mapWithKeys(static fn ($line): array => [$line->key => $line->detail])->all();

    expect($report->headline)->toBe('This server performs as expected')
        ->and($report->state)->toBe(HealthCheckState::Ok)
        ->and($detail['single'])->toBe('About as fast as a dedicated server core.')
        ->and($detail['all'])->toBe('All cores work at full speed together.')
        ->and($detail['steal'])->toBe('Got its full CPU during the test.')
        ->and($detail['write'])->toBe('Like a local NVMe SSD.')
        ->and($detail['fsync'])->toBe('Databases commit fast, 0.8 ms typically.');

    $slowDisk = ServerTestReference::report(ServerTestResult::from([...$fast->toArray(), 'disk' => ['writeMbps' => 60.0, 'randomReadIops' => 400.0, 'fsyncP50Ms' => 9.0, 'fsyncP99Ms' => 48.0]]));
    expect($slowDisk->headline)->toBe('The disk is slow for databases');

    $noDisk = ServerTestReference::report(ServerTestResult::from([...$fast->toArray(), 'disk' => null, 'diskSkipped' => 'low_space', 'arch' => 'riscv64']));
    expect($noDisk->disk)->toBe([])
        ->and($noDisk->diskSkipped)->toContain('less than about 1.3 GB free')
        ->and($noDisk->cpu[0]->detail)->toBe('No reference for this kind of CPU yet.');
});

test('the server test fixtures decode and re-encode schema-valid', function (): void {
    $completion = TaskCompletion::validateAndCreate(json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/task-completion.server-test.json'), true));
    expect(ProtocolSchemas::errors('task-completion', (string) json_encode(hostStealWithoutNulls($completion->toArray()))))->toBe([])
        ->and($completion->results->serverTest?->cpu?->stealPct)->toBe(22.5);
});
