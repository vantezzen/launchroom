<?php

declare(strict_types=1);

use App\Data\Servers\HostFactsData;
use App\Enums\DaemonFeature;
use App\Enums\Servers\HardeningState;
use App\Enums\TeamRole;
use App\Models\Server;
use App\Models\Team;
use App\Queries\ServerHardening;
use Tests\Support\FakeDaemon;
use Tests\Support\ProtocolSchemas;

// Basic hardening (D164): launchroomd reports whether automatic security
// updates and fail2ban run; the server page words it in Server summary.

/**
 * @param  array<string, string>|null  $hardening
 * @param  list<string>  $features
 * @return array<string, mixed>
 */
function hardeningReport(Server $server, ?array $hardening, array $features = ['hardeningStatus'], int $seq = 1): array
{
    $health = ['collectedAt' => now()->toIso8601ZuluString(), 'memory' => ['totalMb' => 8192, 'availableMb' => 6000]];

    if ($hardening !== null) {
        $health['hardening'] = $hardening;
    }

    return [
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'Report', 'serverId' => $server->public_id,
        'observedAt' => now()->toIso8601ZuluString(), 'seq' => $seq, 'full' => true, 'appliedVersion' => 0, 'workloads' => [],
        'host' => ['cpus' => 4, 'memoryMb' => 8192, 'diskTotalMb' => 100_000, 'diskFreeMb' => 50_000, 'daemonVersion' => '0.6.0', 'features' => $features, 'health' => $health],
    ];
}

beforeEach(function (): void {
    $seed = random_bytes(32);
    $this->server = Server::factory()->withSigningSeed($seed)->online()->create();
    $this->daemon = new FakeDaemon($seed)->as($this->server->public_id);
});

test('the Go hardening fixture is accepted and stored', function (): void {
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.hardening.json'), true);
    $fixture['serverId'] = $this->server->public_id;

    $this->daemon->send($this, 'POST', '/daemon/v1/reports', $fixture)->assertNoContent();

    $server = $this->server->refresh();
    expect($server->supportsDaemonFeature(DaemonFeature::HardeningStatus))->toBeTrue()
        ->and($server->host_status?->health?->hardening?->securityUpdates)->toBe(HardeningState::On)
        ->and($server->host_status?->health?->hardening?->fail2ban)->toBe(HardeningState::Off)
        ->and(resolve(ServerHardening::class)->for($server)?->value)->toBe('Security updates on, fail2ban off');
});

test('an unknown hardening state or a missing measure is refused', function (): void {
    $this->daemon->send($this, 'POST', '/daemon/v1/reports', hardeningReport($this->server, ['securityUpdates' => 'maybe', 'fail2ban' => 'on']))->assertUnprocessable();
    $this->daemon->send($this, 'POST', '/daemon/v1/reports', hardeningReport($this->server, ['securityUpdates' => 'on'], seq: 2))->assertUnprocessable();

    expect($this->server->refresh()->host_status)->toBeNull();
});

test('the server page words each combination', function (?array $hardening, array $features, string $value, ?string $detail): void {
    $this->daemon->send($this, 'POST', '/daemon/v1/reports', hardeningReport($this->server, $hardening, $features))->assertNoContent();

    $data = resolve(ServerHardening::class)->for($this->server->refresh());

    expect($data?->value)->toBe($value)
        ->and($data?->detail)->toBe($detail);
})->with([
    'both on' => [['securityUpdates' => 'on', 'fail2ban' => 'on'], ['hardeningStatus'], 'Security updates and fail2ban on', null],
    'both off' => [['securityUpdates' => 'off', 'fail2ban' => 'off'], ['hardeningStatus'], 'Not set up', 'No automatic security updates, no fail2ban'],
    'updates off' => [['securityUpdates' => 'off', 'fail2ban' => 'on'], ['hardeningStatus'], 'Security updates off, fail2ban on', null],
    'not Debian or Ubuntu' => [['securityUpdates' => 'unknown', 'fail2ban' => 'on'], ['hardeningStatus'], 'Fail2ban on', 'Security updates are only checked on Debian and Ubuntu'],
    'services not visible' => [null, ['hardeningStatus'], 'Unknown', 'launchroom can’t see this server’s services'],
    'an older launchroomd' => [null, [], 'Unknown', 'Update launchroom on this server to see it'],
]);

test('nothing reported yet, and nothing at all on a Mac', function (): void {
    expect(resolve(ServerHardening::class)->for($this->server)?->value)->toBe('Not reported yet');

    $this->server->forceFill(['facts' => new HostFactsData(os: 'darwin')])->save();

    expect(resolve(ServerHardening::class)->for($this->server->refresh()))->toBeNull();
});

test('the server page carries the hardening for every member', function (): void {
    $team = Team::query()->findOrFail($this->server->team_id);
    $viewer = memberOf($team, TeamRole::Viewer);
    $this->daemon->send($this, 'POST', '/daemon/v1/reports', hardeningReport($this->server, ['securityUpdates' => 'on', 'fail2ban' => 'on']))->assertNoContent();

    $this->actingAs($viewer)->get(route('servers.show', $this->server->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/show')
            ->where('hardening.value', 'Security updates and fail2ban on')
            ->where('hardening.securityUpdates', 'on')
            ->where('hardening.fail2ban', 'on'));
});
