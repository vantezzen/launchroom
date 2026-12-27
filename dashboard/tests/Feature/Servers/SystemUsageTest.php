<?php

declare(strict_types=1);

use App\Enums\DaemonFeature;
use App\Enums\MetricRange;
use App\Enums\SystemComponent;
use App\Enums\TeamRole;
use App\Models\Server;
use App\Models\Team;
use App\Queries\ServerMetrics;
use App\Support\Metrics\MetricSamples;
use Carbon\CarbonImmutable;
use Tests\Support\FakeDaemon;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| Usage of launchroom's own parts (D169, docs/15 §2.4).
*/

test('the Go fixture’s parts are stored and named in plain words', function (): void {
    Projects::useTestKek();
    CarbonImmutable::setTestNow('2026-12-26 12:01:10');
    $team = Team::factory()->create();
    memberOf($team, TeamRole::Owner);
    $seed = random_bytes(32);
    $server = Server::factory()->withSigningSeed($seed)->online()->create(['team_id' => $team->id]);
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.system-usage.json'), true);
    $fixture['serverId'] = $server->public_id;
    expect(ProtocolSchemas::errors('report', (string) json_encode($fixture)))->toBe([]);

    new FakeDaemon($seed)->as($server->public_id)->send($this, 'POST', '/daemon/v1/reports', $fixture)->assertNoContent();

    $current = resolve(ServerMetrics::class)->server($server->refresh(), MetricRange::Hour)->current;
    expect($server->supportsDaemonFeature(DaemonFeature::SystemUsage))->toBeTrue()
        ->and($current?->stealPct)->toBe(0.0)
        ->and($current->components)->toHaveCount(6);
    $web = collect($current->components)->firstWhere('component', SystemComponent::WebTraffic);
    expect($web->label)->toBe('Web traffic')->and($web->cpuCores)->toBe(1.6)->and($web->memMb)->toBe(240);
    CarbonImmutable::setTestNow();
});

test('unknown parts are dropped and servers without the feature stay unknown', function (): void {
    $now = CarbonImmutable::parse('2026-12-26 12:01:10');
    $row = static fn (array $extra): array => MetricSamples::host(['host' => [['at' => '2026-12-26T12:00:00Z', 'cpuPct' => 5, ...$extra]]], $now)[0];

    expect($row([])['components'])->toBeNull()
        ->and($row(['components' => [['component' => 'next-server', 'cpuCores' => 1], ['component' => 'registry', 'cpuCores' => -1, 'memMb' => 5]]])['components'])
        ->toBe('[{"c":"registry","cpu":null,"mem":5}]');
});

test('every part has a name', function (): void {
    foreach (SystemComponent::cases() as $component) {
        expect($component->label())->not->toBeEmpty()->and($component->detail())->not->toBeEmpty();
    }
});
