<?php

declare(strict_types=1);

use App\Enums\WorkloadPhase;
use App\Models\Placement;
use App\Models\Server;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeploymentUi;
use Tests\Support\FakeDaemon;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
 * Servers report every few seconds and hardly anything changes between two
 * reports: what is the same isn't written again, what changed is, and what
 * isn't in a report never loosens the checks of what is.
 */

beforeEach(function (): void {
    $this->freezeSecond(); // an exit is stored with the time it was reported
    Projects::useTestKek();
    $this->world = DeploymentUi::make();
    $seed = random_bytes(32);
    $this->server = $this->world->server;
    $this->server->forceFill(['signing_public_key' => Server::factory()->withSigningSeed($seed)->make()->signing_public_key])->save();
    $this->daemon = new FakeDaemon($seed)->as($this->server->public_id);
    $this->placement = Placement::query()->where('deployment_id', $this->world->latest($this->world->web)->id)->firstOrFail();
    $this->body = [
        ...json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.ops.json'), true),
        'serverId' => $this->server->public_id,
        'appliedVersion' => 0,
        'events' => [],
        'workloads' => [[
            'id' => $this->placement->workload_id, 'phase' => 'healthy', 'observedAt' => now()->addMinute()->toIso8601ZuluString(), 'restartCount' => 0,
            'health' => ['state' => 'passing', 'consecutiveFailures' => 0, 'attempts' => 3],
        ]],
    ];
    /** Sends a report and returns the columns it wrote, "table.column". */
    $this->written = function (array $body): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->daemon->send($this, 'POST', '/daemon/v1/reports', $body)->assertNoContent();
        $columns = [];

        foreach (DB::getQueryLog() as $query) {
            if (preg_match('/^update "(\w+)" set (.*?) where /', $query['query'], $m) === 1) {
                preg_match_all('/"(\w+)" = /', $m[2], $set);
                $columns = [...$columns, ...array_map(static fn (string $column): string => "{$m[1]}.{$column}", $set[1])];
            }
        }

        DB::disableQueryLog();

        return array_values(array_unique($columns));
    };
});

test('a report that says the same again writes no section again', function (): void {
    $first = ($this->written)($this->body);
    expect($first)->toContain('servers.host_status', 'servers.ingress_status', 'placements.probe');

    $second = ($this->written)([...$this->body, 'seq' => $this->body['seq'] + 1]);

    expect($second)->toContain('servers.last_report_seq')
        ->and(array_intersect($second, ['servers.host_status', 'servers.ingress_status', 'servers.mesh_status', 'servers.runtime', 'servers.facts', 'servers.static_sites', 'servers.last_daemon_exit', 'placements.probe', 'placements.phase', 'placements.last_exit', 'deployments.image_facts']))->toBe([]);
});

test('only the section that changed is written', function (): void {
    ($this->written)($this->body);

    $body = [...$this->body, 'seq' => $this->body['seq'] + 1];
    $body['host']['memoryMb'] = 4242;
    $body['workloads'][0]['phase'] = 'unhealthy';
    $body['workloads'][0]['health']['consecutiveFailures'] = 2;
    $written = ($this->written)($body);

    expect($written)->toContain('servers.host_status', 'placements.phase', 'placements.probe')
        ->not->toContain('servers.ingress_status')
        ->and($this->server->refresh()->host_status?->memoryMb)->toBe(4242)
        ->and($this->placement->refresh()->phase)->toBe(WorkloadPhase::Unhealthy)
        ->and($this->placement->probe?->failures)->toBe(2);
});

test('invalid content of a section is refused', function (string $path, mixed $value): void {
    $body = [...$this->body, 'seq' => 4711];
    Arr::set($body, $path, $value);

    $this->daemon->send($this, 'POST', '/daemon/v1/reports', $body)->assertUnprocessable();
    expect($this->server->refresh()->last_report_seq)->not->toBe(4711);
})->with([
    'a feature that breaks the grammar' => ['host.features', ['linkProbe', "waf\n<b>"]],
    'a feature that is no string' => ['host.features', ['linkProbe', 7]],
    'too many features' => ['host.features', array_fill(0, 129, 'waf')],
    'a workload id' => ['workloads.0.id', 'wl_../../etc'],
    'a phase' => ['workloads.0.phase', 'dancing'],
    'a detected port' => ['workloads.0.detectedPorts', [70000]],
    'a volume id' => ['host.health.disk', ['measuredAt' => '2026-10-17T12:00:05Z', 'volumes' => [['id' => 'vol_x', 'sizeMb' => 1]]]],
    'a peer without its state' => ['host.mesh', ['state' => 'connected', 'checkedAt' => '2026-10-17T12:00:05Z', 'peers' => [['ipv4' => '100.64.0.2']]]],
    'a linked server id' => ['host.links', [['peer' => 'srv_1', 'measuredAt' => '2026-10-17T12:00:05Z']]],
    'an archive without its fields' => ['walArchives', [['workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7']]],
    'a hibernation group' => ['hibernation', [['key' => '../x', 'state' => 'asleep', 'since' => '2026-10-17T12:00:05Z']]],
    'a hibernation event without its group' => ['hibernationEvents', [['seq' => 1, 'at' => '2026-10-17T12:00:05Z', 'kind' => 'woke', 'trigger' => 'idle']]],
    'a control-plane service' => ['controlPlane', ['checkedAt' => '2026-10-17T12:00:05Z', 'services' => [['name' => 'sshd', 'state' => 'running', 'restarts' => 0]]]],
    'a section that is no object' => ['host.runtime', 'rootful'],
]);
