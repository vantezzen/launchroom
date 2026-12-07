<?php

declare(strict_types=1);

use App\Actions\Ingress\SetDnsProvider;
use App\Actions\Servers\CreateEnrollment;
use App\Actions\Servers\Ingress\SwitchServerIngress;
use App\Actions\Servers\Ingress\SwitchServerIngressBack;
use App\Actions\Servers\Ingress\VerifyIngressSwitch;
use App\Actions\Servers\RecordReport;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\Report;
use App\Data\Servers\CreateEnrollmentData;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DnsProvider;
use App\Enums\Servers\ServerIngressMode;
use App\Enums\Servers\SideBySidePlatform;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\InvalidStatusTransition;
use App\Jobs\Servers\VerifyIngressSwitchJob;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\ServerEnrollment;
use App\Models\ServerIngressSwitch;
use App\Models\Team;
use App\Queries\ServerIngressSwitchView;
use App\Services\Dns\EdgeReachability;
use App\Services\Ingress\EdgeIngress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeDaemon;
use Tests\Support\Projects;

/*
| Side-by-side installs (D141, docs/05 §4.6): a server installed beside
| another platform's proxy runs its edge in standby, the owner switches once
| 80 and 443 are free, a signed check on both ports decides, Switch back
| returns to standby.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->seed = random_bytes(32);
    $this->server = Server::factory()->online()->withSigningSeed($this->seed)->create([
        'team_id' => $this->team->id,
        'roles' => ['edge', 'runtime', 'build'],
        'public_ipv4' => '203.0.113.7',
        'daemon_features' => [DaemonFeature::IngressStandby->value],
    ]);
    $this->switch = ServerIngressSwitch::query()->create(['team_id' => $this->team->id, 'server_id' => $this->server->id, 'platform' => SideBySidePlatform::Dokploy]);
});

/**
 * A report of the standby (or public) edge.
 *
 * @param  array<string, mixed>  $ingress
 */
function sbsReport(Server $server, array $ingress): void
{
    static $seq = 0;
    $seq++;

    resolve(RecordReport::class)->handle($server->refresh(), Report::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1',
        'kind' => 'Report',
        'serverId' => $server->public_id,
        'observedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'seq' => (int) (microtime(true) * 1_000_000) + $seq,
        'full' => true,
        'appliedVersion' => $server->desired_version,
        'workloads' => [],
        'ingress' => ['routes' => 1, ...$ingress],
    ]));
}

function sbsStandby(Server $server, bool $free80 = true, bool $free443 = true): void
{
    sbsReport($server, ['state' => 'applied', 'mode' => 'standby', 'standby' => [
        'httpPort' => 18080, 'httpsPort' => 18443,
        'ports' => [
            $free80 ? ['port' => 80, 'free' => true] : ['port' => 80, 'free' => false, 'process' => 'docker-proxy'],
            $free443 ? ['port' => 443, 'free' => true] : ['port' => 443, 'free' => false, 'process' => 'docker-proxy'],
        ],
    ]]);
}

/**
 * @return array<string, mixed>
 */
function sbsCaddy(Server $server): array
{
    resolve(RenderNodeState::class)->handle($server->refresh());

    return Projects::nodeState($server)['system']['caddy'];
}

/** Answers the signed check like the edge of $seed's server would (or another key). */
function sbsFakeEdge(Server $server, string $seed, array $answers = []): void
{
    Http::fake(function (Request $request) use ($server, $seed, $answers) {
        $url = $request->url();
        $scheme = str_starts_with($url, 'https://') ? 'https' : 'http';

        if (($answers[$scheme] ?? 'signed') === 'down') {
            throw new ConnectionException('Connection refused');
        }

        $nonce = substr($url, strrpos($url, '/') + 1);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $key = sodium_crypto_sign_seed_keypair(($answers[$scheme] ?? 'signed') === 'foreign' ? str_repeat('x', 32) : $seed);
        $signature = sodium_crypto_sign_detached(EdgeReachability::MESSAGE_PREFIX.$host."\n".$nonce, sodium_crypto_sign_secretkey($key));

        return Http::response(['serverId' => $server->public_id, 'signature' => base64_encode($signature)]);
    });
}

test('the transition table: standby → switching → public, back to standby', function (): void {
    expect(ServerIngressMode::Standby->allowedTransitions())->toBe([ServerIngressMode::Switching])
        ->and(ServerIngressMode::Switching->allowedTransitions())->toBe([ServerIngressMode::Public, ServerIngressMode::Standby])
        ->and(ServerIngressMode::Public->allowedTransitions())->toBe([ServerIngressMode::Standby])
        ->and(fn () => $this->switch->transitionTo(ServerIngressMode::Public))->toThrow(InvalidStatusTransition::class);
});

test('the edge is rendered in standby only with the feature; without it, no Caddy at all', function (): void {
    expect(sbsCaddy($this->server)['ingress'])->toBe('standby')
        ->and(sbsCaddy($this->server)['enabled'])->toBeTrue();

    $this->server->forceFill(['daemon_features' => []])->save();
    expect(sbsCaddy($this->server))->toBe(['enabled' => false]);

    $this->server->forceFill(['daemon_features' => [DaemonFeature::IngressStandby->value]])->save();
    $this->switch->forceFill(['status' => ServerIngressMode::Public])->save();
    expect(sbsCaddy($this->server))->not->toHaveKey('ingress')
        ->and(sbsCaddy($this->server)['enabled'])->toBeTrue();
});

test('Switch now needs both ports free in a standby report', function (): void {
    $switch = resolve(SwitchServerIngress::class);

    expect(fn () => $switch->handle($this->server, AuditActor::system()))->toThrow(DomainRuleViolation::class, 'hasn’t reported its ports');

    sbsStandby($this->server, free443: false);
    expect(fn () => $switch->handle($this->server, AuditActor::system()))->toThrow(DomainRuleViolation::class, 'Port 443 is still in use by docker-proxy');

    sbsStandby($this->server);
    expect($switch->handle($this->server, AuditActor::system())->status)->toBe(ServerIngressMode::Switching)
        ->and(sbsCaddy($this->server))->not->toHaveKey('ingress')
        ->and(AuditEvent::query()->where('action', AuditAction::ServerIngressSwitched->value)->sole()->meta)->toBe(['platform' => 'dokploy'])
        ->and(fn () => $switch->handle($this->server, AuditActor::system()))->toThrow(DomainRuleViolation::class, 'already switching');
});

test('a public report starts the signed check; a port still taken blocks the switch', function (): void {
    Bus::fake([VerifyIngressSwitchJob::class]);
    sbsStandby($this->server);
    resolve(SwitchServerIngress::class)->handle($this->server, AuditActor::system());

    sbsReport($this->server, ['state' => 'applied', 'mode' => 'public']);
    Bus::assertDispatched(VerifyIngressSwitchJob::class, fn (VerifyIngressSwitchJob $job): bool => $job->serverId === $this->server->id);

    sbsReport($this->server, ['state' => 'failed', 'mode' => 'standby', 'reason' => 'port_in_use', 'port' => 443, 'process' => 'docker-proxy']);
    $switch = $this->switch->refresh();

    expect($switch->status)->toBe(ServerIngressMode::Standby)
        ->and($switch->last_error)->toBe('Port 443 is still in use by docker-proxy. Stop the old proxy, then switch again.')
        ->and(sbsCaddy($this->server)['ingress'])->toBe('standby')
        ->and(AuditEvent::query()->where('action', AuditAction::ServerIngressSwitchBlocked->value)->count())->toBe(1);
});

test('the check passes only with this server\'s signature on 80 and 443', function (): void {
    $this->switch->forceFill(['status' => ServerIngressMode::Switching])->save();
    sbsFakeEdge($this->server, $this->seed);

    $result = resolve(VerifyIngressSwitch::class)->handle($this->server, final: true);

    expect($result?->ok)->toBeTrue()
        ->and($this->switch->refresh()->status)->toBe(ServerIngressMode::Public)
        ->and($this->switch->switched_at)->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://203.0.113.7'.EdgeReachability::PATH.substr($request->url(), strrpos($request->url(), '/') + 1));
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://203.0.113.7/'));
});

test('another key on 443 blocks the switch on the last attempt; earlier attempts keep it open', function (): void {
    $this->switch->forceFill(['status' => ServerIngressMode::Switching])->save();
    sbsFakeEdge($this->server, $this->seed, ['https' => 'foreign']);

    $first = resolve(VerifyIngressSwitch::class)->handle($this->server, final: false);
    expect($first?->ok)->toBeFalse()
        ->and($this->switch->refresh()->status)->toBe(ServerIngressMode::Switching);

    resolve(VerifyIngressSwitch::class)->handle($this->server, final: true);
    expect($this->switch->refresh()->status)->toBe(ServerIngressMode::Standby)
        ->and($this->switch->last_error)->toBe('Port 443 answers, but not from launchroom: something still forwards it, often a Docker swarm service.');
});

test('nothing answering on 80 blocks the switch', function (): void {
    $this->switch->forceFill(['status' => ServerIngressMode::Switching])->save();
    sbsFakeEdge($this->server, $this->seed, ['http' => 'down']);

    resolve(VerifyIngressSwitch::class)->handle($this->server, final: true);
    expect($this->switch->refresh()->last_error)->toStartWith('Nothing answered on port 80');
});

test('Switch back returns a public server to standby, audited', function (): void {
    $this->switch->forceFill(['status' => ServerIngressMode::Public, 'switched_at' => now()])->save();

    resolve(SwitchServerIngressBack::class)->handle($this->server, AuditActor::system());

    expect($this->switch->refresh()->status)->toBe(ServerIngressMode::Standby)
        ->and($this->switch->switched_back_at)->not->toBeNull()
        ->and(sbsCaddy($this->server)['ingress'])->toBe('standby')
        ->and(AuditEvent::query()->where('action', AuditAction::ServerIngressSwitchedBack->value)->sole()->meta)->toBe(['from' => 'public', 'platform' => 'dokploy'])
        ->and(fn () => resolve(SwitchServerIngressBack::class)->handle($this->server, AuditActor::system()))->toThrow(DomainRuleViolation::class);
});

test('routes: admins switch, viewers can\'t, other teams don\'t see the server', function (): void {
    $admin = memberOf($this->team, TeamRole::Admin);
    $viewer = memberOf($this->team, TeamRole::Viewer);
    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    sbsStandby($this->server);

    $this->actingAs($viewer)->post(route('servers.ingress-switch.store', $this->server->public_id))->assertForbidden();
    $this->actingAs($stranger)->post(route('servers.ingress-switch.store', $this->server->public_id))->assertNotFound();
    $this->actingAs($admin)->post(route('servers.ingress-switch.store', $this->server->public_id))->assertRedirect();
    expect($this->switch->refresh()->status)->toBe(ServerIngressMode::Switching);

    $this->actingAs($viewer)->delete(route('servers.ingress-switch.destroy', $this->server->public_id))->assertForbidden();
    $this->actingAs($admin)->delete(route('servers.ingress-switch.destroy', $this->server->public_id))->assertRedirect();
    expect($this->switch->refresh()->status)->toBe(ServerIngressMode::Standby);
});

test('the server page shows the card with ports, certificates and the swarm', function (): void {
    $admin = memberOf($this->team, TeamRole::Admin);
    sbsStandby($this->server, free80: false);

    $this->actingAs($admin)->get(route('servers.show', $this->server->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('ingressSwitch.status', 'standby')
            ->where('ingressSwitch.platform', 'dokploy')
            ->where('ingressSwitch.portsFree', false)
            ->where('ingressSwitch.ports.0.process', 'docker-proxy')
            ->where('ingressSwitch.ports.1.free', true)
            ->where('ingressSwitch.canSwitch', true));

    // A week after the switch the card is gone.
    $this->switch->forceFill(['status' => ServerIngressMode::Public, 'switched_at' => now()->subDays(8)])->save();
    $this->actingAs($admin)->get(route('servers.show', $this->server->public_id))
        ->assertInertia(fn ($page) => $page->where('ingressSwitch', null));
});

test('the busiest registered domain is counted', function (): void {
    expect(ServerIngressSwitchView::crowdedDomain(['a.example.com', 'b.example.com', 'shop.example.co.uk', 'x.other.org']))->toBe(['example.com', 2])
        ->and(ServerIngressSwitchView::crowdedDomain([]))->toBe([null, 0]);
});

test('in standby the dashboard host joins the DNS-01 names of the control-plane edge', function (): void {
    config(['launchroom.ingress.caddy_modules' => true, 'app.url' => 'https://dash.example.net']);
    InstanceSettings::current()->forceFill(['apps_domain' => 'apps.example.com'])->save();
    resolve(SetDnsProvider::class)->handle(DnsProvider::Cloudflare, ['token' => 'cf-token-SECRET'], AuditActor::system());
    $this->server->forceFill(['is_control_plane' => true, 'daemon_features' => [DaemonFeature::IngressStandby->value, DaemonFeature::DnsProviders->value]])->save();

    $standby = resolve(EdgeIngress::class)->for($this->server->refresh());
    $this->switch->forceFill(['status' => ServerIngressMode::Public])->save();
    $public = resolve(EdgeIngress::class)->for($this->server->refresh());

    expect($standby?->dns['domains'] ?? null)->toBe(['apps.example.com', 'dash.example.net'])
        ->and($public?->dns['domains'] ?? null)->toBe(['apps.example.com'])
        ->and($standby?->dns['fingerprint'])->not->toBe($public?->dns['fingerprint']);
});

test('bootstrap-local --ingress=standby enrolls the server in standby; a re-run keeps a switched server public', function (): void {
    $this->artisan('launchroom:servers:bootstrap-local', ['--team' => $this->team->public_id, '--ingress' => 'standby', '--platform' => 'coolify'])->assertSuccessful();
    expect(ServerEnrollment::query()->where('is_control_plane', true)->latest('id')->firstOrFail()->side_by_side)->toBe(SideBySidePlatform::Coolify);

    $this->artisan('launchroom:servers:bootstrap-local', ['--ingress' => 'public'])->assertFailed();
    $this->artisan('launchroom:servers:bootstrap-local', ['--team' => $this->team->public_id, '--ingress' => 'standby', '--platform' => 'nginx'])->assertFailed();

    // The enrolled control-plane server was switched: a forced re-enrollment doesn't put it back.
    $this->server->forceFill(['is_control_plane' => true])->save();
    $this->switch->forceFill(['status' => ServerIngressMode::Public])->save();
    $this->artisan('launchroom:servers:bootstrap-local', ['--team' => $this->team->public_id, '--ingress' => 'standby', '--force' => true])->assertSuccessful();
    expect(ServerEnrollment::query()->where('is_control_plane', true)->latest('id')->firstOrFail()->side_by_side)->toBeNull();
});

test('passkey registration is hidden on localhost while the dashboard runs beside another proxy', function (): void {
    $this->server->forceFill(['is_control_plane' => true])->save();
    $owner = memberOf($this->team, TeamRole::Owner);

    $this->actingAs($owner)->get('http://localhost/settings/security')
        ->assertInertia(fn ($page) => $page->where('passkeyRegistrationBlocked', true));

    $this->switch->forceFill(['status' => ServerIngressMode::Public])->save();
    $this->actingAs($owner)->get('http://localhost/settings/security')
        ->assertInertia(fn ($page) => $page->where('passkeyRegistrationBlocked', false));
});

test('the add-server page asks to switch first', function (): void {
    $this->server->forceFill(['is_control_plane' => true])->save();
    $owner = memberOf($this->team, TeamRole::Owner);

    $this->actingAs($owner)->get(route('servers.create'))
        ->assertInertia(fn ($page) => $page->where('controlPlaneBesideProxy', true));
});

test('the enrolled server starts in standby with the enrollment\'s platform, and gets no Caddy until it announces the feature', function (): void {
    $team = Team::factory()->create();
    $token = resolve(CreateEnrollment::class)->handle($team, new CreateEnrollmentData(['edge', 'runtime', 'build']), null, AuditActor::system(), true, SideBySidePlatform::CapRover)->token;
    $daemon = new FakeDaemon;

    $serverId = $daemon->send($this, 'POST', '/daemon/v1/enroll', $daemon->enrollBody($token))->assertCreated()->json('serverId');
    $server = Server::query()->where('public_id', $serverId)->sole();

    expect($server->ingressSwitch()->sole()->status)->toBe(ServerIngressMode::Standby)
        ->and($server->ingressSwitch()->sole()->platform)->toBe(SideBySidePlatform::CapRover)
        ->and(Projects::nodeState($server)['system']['caddy'])->toBe(['enabled' => false]);
});
