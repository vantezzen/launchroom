<?php

declare(strict_types=1);

use App\Actions\Servers\RecordPublicReach;
use App\Data\Servers\PublicEntryServerData;
use App\Enums\AuditAction;
use App\Enums\ServerRole;
use App\Enums\Servers\PublicEntryStatus;
use App\Enums\TeamRole;
use App\Jobs\Servers\CheckPublicReachJob;
use App\Models\AuditEvent;
use App\Models\Server;
use App\Models\ServerEnrollment;
use App\Models\Team;
use App\Queries\PublicEntryOverview;
use App\Services\Dns\EdgeAddresses;
use App\Services\Dns\EdgeReachability;
use App\Services\Dns\ReachabilityResult;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeDaemon;
use Tests\Support\ProtocolSchemas;

/*
| Public entry for servers behind NAT (D151, docs/05 §4.4): detection (a
| report says NAT, the signed check from outside fails), "Public server in
| front" in Add server, the move of the edge role once the entry answers,
| and DNS records that point at the public server.
*/

/** launchroomd's signed answer to the reachability check, for the request's host. */
function entryReachAnswer(Request $request, string $seed, string $serverId): array
{
    $url = parse_url($request->url());
    $nonce = substr((string) ($url['path'] ?? ''), strlen(EdgeReachability::PATH));
    $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));

    return ['serverId' => $serverId, 'signature' => base64_encode(sodium_crypto_sign_detached(EdgeReachability::MESSAGE_PREFIX.($url['host'] ?? '')."\n".$nonce, $secret))];
}

beforeEach(function (): void {
    config(['launchroom.server_health.private_addresses' => false, 'launchroom.dns.reachability' => true]);
    $this->team = Team::factory()->create();
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->homeSeed = random_bytes(32);
    // A mini PC at home: runs, builds and (so far) serves traffic, behind the router.
    $this->home = Server::factory()->withSigningSeed($this->homeSeed)->online()->create([
        'team_id' => $this->team->id,
        'name' => 'home-1',
        'roles' => [ServerRole::Edge, ServerRole::Runtime, ServerRole::Build],
        'public_ipv4' => '95.217.10.20',
        'behind_nat' => true,
        'public_reachable' => false,
        'public_reach_checked_at' => now(),
        'public_reach_error' => 'nothing answered on port 80 in time',
    ]);
});

function publicEntryServer(Team $team, string $seed, array $attributes = []): Server
{
    return Server::factory()->withSigningSeed($seed)->online()->create([
        'team_id' => $team->id,
        'name' => 'vps-1',
        'roles' => [ServerRole::Edge],
        'public_ipv4' => '49.12.10.10',
        'public_entry' => PublicEntryStatus::Checking,
        'approved_at' => now(),
        ...$attributes,
    ]);
}

test('the Go fixture with behindNat is accepted, stored, and an edge behind NAT is checked from outside', function (): void {
    Queue::fake([CheckPublicReachJob::class]);
    $this->home->forceFill(['behind_nat' => null, 'public_reachable' => null])->save();
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.behind-nat.json'), true);
    $fixture['serverId'] = $this->home->public_id;

    new FakeDaemon($this->homeSeed)->as($this->home->public_id)->send($this, 'POST', '/daemon/v1/reports', $fixture)->assertNoContent();

    expect($this->home->refresh()->behind_nat)->toBeTrue()
        ->and($this->home->public_ipv4)->toBe('93.184.216.34');
    Queue::assertPushed(CheckPublicReachJob::class, fn (CheckPublicReachJob $job): bool => $job->serverId === $this->home->id);
});

test('the check asks the server’s own IPv4 on port 80 and only this server’s answer counts', function (): void {
    $this->home->forceFill(['public_reachable' => null])->save();
    $otherSeed = random_bytes(32);
    $other = publicEntryServer($this->team, $otherSeed, ['public_entry' => null]);
    $answering = [$this->homeSeed, $this->home->public_id];
    Http::fake(function (Request $request) use (&$answering) {
        return Http::response(entryReachAnswer($request, ...$answering));
    });

    $result = resolve(EdgeReachability::class)->checkServer($this->home);

    expect($result->reached)->toBeTrue();
    Http::assertSent(fn (Request $request): bool => preg_match('#^http://95\.217\.10\.20/\.well-known/launchroom/check/[A-Za-z0-9_-]{32}$#', $request->url()) === 1);

    // A port forward to another of our servers is not this server.
    $answering = [$otherSeed, $other->public_id];
    $foreign = resolve(EdgeReachability::class)->checkServer($this->home);
    expect($foreign->reached)->toBeFalse()
        ->and($foreign->error)->toBe('vps-1 answered instead');
});

test('a team whose only edge is hidden behind NAT needs a public entry, with Add server as the fix', function (): void {
    $overview = resolve(PublicEntryOverview::class)->forTeam($this->team, $this->admin);

    expect($overview->needed)->toBeTrue()
        ->and($overview->shows())->toBeTrue()
        ->and(array_map(fn (PublicEntryServerData $server): string => $server->name, $overview->hidden))->toBe(['home-1'])
        ->and($overview->addUrl)->toContain('machine=entry')
        ->and($overview->candidate)->toBeNull();

    // A server with a public address but no edge role is offered instead.
    Server::factory()->online()->create(['team_id' => $this->team->id, 'name' => 'cloud-1', 'roles' => [ServerRole::Runtime], 'public_ipv4' => '49.12.10.50']);
    expect(resolve(PublicEntryOverview::class)->forTeam($this->team, $this->admin)->candidate?->name)->toBe('cloud-1');

    // A home edge with forwarded ports (the check passes) needs nothing.
    $this->home->forceFill(['public_reachable' => true])->save();
    expect(resolve(PublicEntryOverview::class)->forTeam($this->team, $this->admin)->needed)->toBeFalse();
});

test('the server page and its Network tab carry the note', function (): void {
    $this->actingAs($this->admin)->get(route('servers.show', $this->home))
        ->assertInertia(fn ($page) => $page->where('publicEntry.needed', true)
            ->where('publicEntry.hidden.0.name', 'home-1')
            ->where('publicEntry.entry', null));
});

test('Public server in front issues a token for Serve traffic only', function (): void {
    $this->actingAs($this->admin)->get(route('servers.create', ['machine' => 'entry', 'step' => 'roles']))
        ->assertInertia(fn ($page) => $page->where('publicEntry.needed', true));

    $this->actingAs($this->admin)
        ->post(route('servers.enrollments.store'), ['roles' => ['edge', 'runtime'], 'machine' => 'entry'])
        ->assertSessionHasErrors('roles');

    $this->actingAs($this->admin)
        ->post(route('servers.enrollments.store'), ['roles' => ['edge'], 'machine' => 'entry'])
        ->assertRedirect();

    $enrollment = ServerEnrollment::query()->sole();
    expect($enrollment->public_entry)->toBeTrue()
        // A team admin can't admit it to the instance's certificate storage.
        ->and($enrollment->shared_edge)->toBeFalse();
});

test('in front of the control plane, an instance owner’s entry shares the certificate storage from enrollment', function (): void {
    $this->home->forceFill(['is_control_plane' => true])->save();
    $owner = memberOf($this->team, TeamRole::Owner);
    $owner->forceFill(['is_instance_owner' => true])->save();

    $this->actingAs($owner)->post(route('servers.enrollments.store'), ['roles' => ['edge'], 'machine' => 'entry'])->assertRedirect();
    $enrollment = ServerEnrollment::query()->sole();
    expect($enrollment->shared_edge)->toBeTrue();

    $token = $this->app['session.store']->get('launchroom.join_token');
    $daemon = new FakeDaemon;
    $daemon->send($this, 'POST', '/daemon/v1/enroll', $daemon->enrollBody($token))->assertCreated();

    $entry = Server::query()->whereKey($enrollment->refresh()->server_id)->sole();
    expect($entry->public_entry)->toBe(PublicEntryStatus::Checking)
        ->and($entry->roles->all())->toBe([ServerRole::Edge])
        ->and($entry->isSharedEdge())->toBeTrue();
});

test('once the entry answers, the home server stops serving traffic and DNS points at the entry', function (): void {
    $seed = random_bytes(32);
    $entry = publicEntryServer($this->team, $seed);

    // Before the move: the hidden home edge is already left out of the records.
    expect(resolve(EdgeAddresses::class)->addresses($this->team->id))->toBe(['49.12.10.10']);

    Http::fake(fn (Request $request) => Http::response(entryReachAnswer($request, $seed, $entry->public_id)));
    new CheckPublicReachJob($entry->id)->handle(resolve(EdgeReachability::class), resolve(RecordPublicReach::class));

    $entry->refresh();
    expect($entry->public_entry)->toBe(PublicEntryStatus::Moved)
        ->and($entry->public_entry_moved_at)->not->toBeNull()
        ->and($entry->public_reachable)->toBeTrue()
        ->and($this->home->refresh()->roles->all())->toBe([ServerRole::Runtime, ServerRole::Build])
        ->and(resolve(EdgeAddresses::class)->records($this->team->id))->toBe([['A', '49.12.10.10']]);

    $audit = AuditEvent::query()->where('action', AuditAction::PublicEntryMoved->value)->sole();
    expect($audit->meta['moved'])->toBe([$this->home->public_id]);

    // The note on the home server's page names the entry and the move.
    $overview = resolve(PublicEntryOverview::class)->forTeam($this->team, $this->admin);
    expect($overview->needed)->toBeFalse()
        ->and($overview->entry?->name)->toBe('vps-1')
        ->and($overview->entryStatus)->toBe(PublicEntryStatus::Moved)
        ->and($overview->shows())->toBeFalse();
});

test('the control-plane server keeps its edge role for the dashboard and stays out of the records', function (): void {
    $this->home->forceFill(['is_control_plane' => true])->save();
    $entry = publicEntryServer($this->team, random_bytes(32));

    resolve(RecordPublicReach::class)->handle($entry, ReachabilityResult::reached($entry->public_id, $entry->name));

    expect($this->home->refresh()->hasRole(ServerRole::Edge))->toBeTrue()
        ->and($entry->refresh()->public_entry)->toBe(PublicEntryStatus::Moved)
        ->and(resolve(EdgeAddresses::class)->addresses($this->team->id))->toBe(['49.12.10.10'])
        ->and(resolve(PublicEntryOverview::class)->forTeam($this->team, $this->admin)->keepsDashboard)->toBe('home-1');
});

test('an entry the internet can’t reach yet stays checking for a few minutes, then says so, and moves once it answers', function (): void {
    $entry = publicEntryServer($this->team, random_bytes(32));
    $record = resolve(RecordPublicReach::class);

    $record->handle($entry, ReachabilityResult::failed('nothing answered on port 80 in time'));
    expect($entry->refresh()->public_entry)->toBe(PublicEntryStatus::Checking)
        ->and($this->home->refresh()->hasRole(ServerRole::Edge))->toBeTrue();

    $this->travel(6)->minutes();
    $record->handle($entry, ReachabilityResult::failed('nothing answered on port 80 in time'));
    $overview = resolve(PublicEntryOverview::class)->forTeam($this->team, $this->admin);
    expect($entry->refresh()->public_entry)->toBe(PublicEntryStatus::Unreachable)
        ->and($overview->entryError)->toBe('nothing answered on port 80 in time')
        ->and($overview->shows())->toBeTrue();

    $record->handle($entry, ReachabilityResult::reached($entry->public_id, $entry->name));
    expect($entry->refresh()->public_entry)->toBe(PublicEntryStatus::Moved)
        ->and($this->home->refresh()->hasRole(ServerRole::Edge))->toBeFalse();
});

test('the scheduled round checks edges behind NAT and entries not moved yet, nothing else', function (): void {
    Queue::fake([CheckPublicReachJob::class]);
    $entry = publicEntryServer($this->team, random_bytes(32));
    $moved = publicEntryServer($this->team, random_bytes(32), ['name' => 'vps-old', 'public_entry' => PublicEntryStatus::Moved, 'public_ipv4' => '49.12.10.11']);
    $public = Server::factory()->online()->create(['team_id' => $this->team->id, 'roles' => [ServerRole::Edge], 'public_ipv4' => '49.12.10.12']);

    Artisan::call('launchroom:servers:check-public-reach');

    $checked = Queue::pushed(CheckPublicReachJob::class)->map(fn (CheckPublicReachJob $job): int => $job->serverId)->sort()->values()->all();
    expect($checked)->toBe(collect([$this->home->id, $entry->id])->sort()->values()->all())
        ->and($checked)->not->toContain($moved->id)
        ->and($checked)->not->toContain($public->id);
});

test('Check again needs the right to change the server', function (): void {
    $member = memberOf($this->team, TeamRole::Viewer);
    Http::fake(fn (Request $request) => Http::response(entryReachAnswer($request, $this->homeSeed, $this->home->public_id)));

    $this->actingAs($member)->post(route('servers.public-reach.store', $this->home))->assertForbidden();

    $this->actingAs($this->admin)->post(route('servers.public-reach.store', $this->home))->assertRedirect();
    expect($this->home->refresh()->public_reachable)->toBeTrue()
        ->and($this->home->public_reach_error)->toBeNull();
});

test('another team never sees this team’s servers in the note', function (): void {
    $other = Team::factory()->create();
    $outsider = memberOf($other, TeamRole::Admin);

    $overview = resolve(PublicEntryOverview::class)->forTeam($other, $outsider);
    expect($overview->needed)->toBeFalse()->and($overview->hidden)->toBe([]);

    // Scoped binding: another team's server doesn't exist for them.
    $this->actingAs($outsider)->post(route('servers.public-reach.store', $this->home))->assertNotFound();
});
