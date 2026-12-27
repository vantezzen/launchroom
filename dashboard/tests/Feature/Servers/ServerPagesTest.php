<?php

declare(strict_types=1);

use App\Actions\Servers\MarkServerSeen;
use App\Enums\AuditAction;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\NodeStateVersion;
use App\Models\Server;
use App\Models\ServerEnrollment;
use App\Models\Team;
use App\Support\InstallCommands;

beforeEach(function (): void {
    $this->team = Team::factory()->create();
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
});

test('the servers list shows the current team’s servers only', function (): void {
    Server::factory()->online()->create(['team_id' => $this->team->id, 'name' => 'mine']);
    Server::factory()->online()->create(['name' => 'theirs']);

    $this->actingAs($this->viewer)->get(route('servers.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/index')
            ->has('servers', 1)
            ->where('servers.0.name', 'mine')
            ->where('servers.0.status', 'online')
            ->where('canAddServer', false));
});

test('server detail exposes a key fingerprint, never the key', function (): void {
    $server = Server::factory()->online()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->viewer)->get(route('servers.show', $server->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/show')
            ->where('server.id', $server->public_id)
            ->where('server.signingKeyFingerprint', fn (string $fp): bool => str_starts_with($fp, 'SHA256:'))
            ->missing('server.signingPublicKey')
            ->where('server.canRevoke', false));

    expect($server->toArray())->not->toHaveKeys(['signing_public_key', 'sealing_public_key']);
});

test('the waiting page shows a connected server with its private network state and the team’s other servers', function (): void {
    Server::factory()->online()->create(['team_id' => $this->team->id, 'is_control_plane' => true, 'mesh_ip' => '100.64.0.1']);
    Server::factory()->online()->create();
    $server = Server::factory()->online()->create(['team_id' => $this->team->id, 'name' => 'new-box']);
    $server->forceFill(['mesh_status' => ['state' => 'connected', 'ipv4' => '100.64.0.2', 'ipv6' => null, 'message' => null, 'checkedAt' => null, 'peers' => [['ipv4' => '100.64.0.1', 'online' => true, 'connection' => 'relay', 'relay' => 'fra', 'lastHandshake' => null]]]])->save();
    $enrollment = ServerEnrollment::query()->create([
        'team_id' => $this->team->id,
        'token_hash' => hash('sha256', 'unused'),
        'roles' => [ServerRole::Runtime],
        'expires_at' => now()->addMinutes(30),
    ]);
    $enrollment->forceFill(['used_at' => now(), 'server_id' => $server->id])->save();

    $this->actingAs($this->admin)->get(route('servers.enrollments.show', $enrollment->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/enrollment')
            ->where('enrollment.server.name', 'new-box')
            ->where('enrollment.server.mesh.state', 'connected')
            ->where('enrollment.server.mesh.pathToControlPlane', 'relay')
            // The other team's server doesn't count.
            ->where('otherServers', 1));
});

test('servers of other teams are not found', function (): void {
    $foreign = Server::factory()->online()->create();

    $this->actingAs($this->admin)->get(route('servers.show', $foreign->public_id))->assertNotFound();
    $this->actingAs($this->admin)->post(route('servers.revoke', $foreign->public_id))->assertNotFound();
    $this->actingAs($this->admin)->get('/servers/srv_not-a-valid-id')->assertNotFound();
});

test('adding a server preserves build-only roles and hostname without password confirmation', function (): void {
    $this->actingAs($this->admin)->post(route('servers.enrollments.store'), ['roles' => ['build'], 'name' => 'builder'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $this->actingAs($this->viewer)
        ->post(route('servers.enrollments.store'), ['roles' => ['runtime']])->assertForbidden();
    $this->actingAs($this->viewer)->get(route('servers.create'))->assertForbidden();

    expect(ServerEnrollment::query()->count())->toBe(1);
    $enrollment = ServerEnrollment::query()->sole();
    expect($enrollment->name)->toBe('builder')
        ->and($enrollment->roles->map->value->all())->toBe(['build']);
});

test('roles are validated', function (): void {
    $this->actingAs($this->admin)
        ->post(route('servers.enrollments.store'), ['roles' => ['root']])->assertSessionHasErrors('roles.0');
    $this->actingAs($this->admin)
        ->post(route('servers.enrollments.store'), ['roles' => []])->assertSessionHasErrors('roles');
});

test('enrollments of other teams are not found', function (): void {
    $other = Team::factory()->create();
    $enrollment = ServerEnrollment::query()->create(['team_id' => $other->id, 'token_hash' => str_repeat('a', 64), 'roles' => [], 'expires_at' => now()->addHour()]);

    $this->actingAs($this->admin)->get(route('servers.enrollments.show', $enrollment->public_id))->assertNotFound();
});

test('admins approve pending servers, which renders their first desired state', function (): void {
    $server = Server::factory()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->admin)->post(route('servers.approve', $server->public_id))->assertRedirect();

    expect($server->refresh()->status)->toBe(ServerStatus::Online)
        ->and($server->approved_by)->toBe($this->admin->id)
        ->and(NodeStateVersion::query()->where('server_id', $server->id)->count())->toBe(1);

    // Approving twice is not allowed (policy: only pending servers).
    $this->actingAs($this->admin)->post(route('servers.approve', $server->public_id))->assertForbidden();
});

test('admins revoke servers; viewers cannot', function (): void {
    $server = Server::factory()->online()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->viewer)->post(route('servers.revoke', $server->public_id))->assertForbidden();
    $this->actingAs($this->admin)->post(route('servers.revoke', $server->public_id))->assertRedirect();

    expect($server->refresh()->status)->toBe(ServerStatus::Revoked)
        ->and($server->revoked_at)->not->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::ServerRevoked->value)->count())->toBe(1);
});

test('servers that stop polling become unreachable, then offline, and recover', function (): void {
    $server = Server::factory()->online()->create(['team_id' => $this->team->id]);

    $this->travel(80)->seconds();
    $this->artisan('launchroom:servers:check-liveness');
    expect($server->refresh()->status)->toBe(ServerStatus::Unreachable);

    $this->travel(301)->seconds();
    $this->artisan('launchroom:servers:check-liveness');
    expect($server->refresh()->status)->toBe(ServerStatus::Offline);

    resolve(MarkServerSeen::class)->handle($server);
    expect($server->refresh()->status)->toBe(ServerStatus::Online);
});

test('the servers grid lists waiting enrolments, replaceable servers and the realtime channel', function (): void {
    $dead = Server::factory()->create(['team_id' => $this->team->id, 'status' => ServerStatus::Unreachable, 'last_seen_at' => now()->subMinutes(8)]);
    $connected = Server::factory()->online()->create(['team_id' => $this->team->id]);
    ServerEnrollment::query()->create(['team_id' => $this->team->id, 'token_hash' => str_repeat('a', 64), 'roles' => ['build'], 'expires_at' => now()->addHour()]);
    ServerEnrollment::query()->create(['team_id' => $this->team->id, 'token_hash' => str_repeat('b', 64), 'roles' => ['runtime'], 'expires_at' => now()->subMinute()]);
    ServerEnrollment::query()->create(['team_id' => $this->team->id, 'token_hash' => str_repeat('c', 64), 'roles' => ['runtime'], 'expires_at' => now()->addHour()])
        ->forceFill(['used_at' => now(), 'server_id' => $connected->id])->save();

    $this->actingAs($this->admin)->get(route('servers.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/index')
            ->where('teamId', $this->team->public_id)
            ->has('pendingEnrollments', 1)
            ->where('pendingEnrollments.0.roles', ['build'])
            ->where('replaceable', [$dead->public_id]));

    // Viewers can't add servers, so they don't see install links waiting either.
    $this->actingAs($this->viewer)->get(route('servers.index'))
        ->assertInertia(fn ($page) => $page->has('pendingEnrollments', 0)->where('replaceable', []));
});

test('edge servers show how public traffic reaches them', function (): void {
    $edge = Server::factory()->online()->create(['team_id' => $this->team->id, 'roles' => ['edge', 'runtime']]);
    $worker = Server::factory()->online()->create(['team_id' => $this->team->id, 'roles' => ['runtime']]);

    $this->actingAs($this->viewer)->get(route('servers.show', $edge->public_id))
        ->assertInertia(fn ($page) => $page->where('edge.id', $edge->public_id)->where('teamId', $this->team->public_id));
    $this->actingAs($this->viewer)->get(route('servers.show', $worker->public_id))
        ->assertInertia(fn ($page) => $page->where('edge', null));
});

test('a server page has deep-linkable tabs that load only their own props', function (): void {
    $server = Server::factory()->for($this->team)->online()->create();

    $this->actingAs($this->viewer)->get(route('servers.show', $server->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/show')
            ->where('tab', 'overview')
            ->has('health')
            // Below the fold: loaded after the first paint (D169).
            ->missing('placement')
            ->has('roleHints')
            ->has('retiredVolumes')
            ->missing('meshPeers')
            ->missing('canUpdateRoles')
            ->missing('measureLinks')
            ->loadDeferredProps(fn ($reload) => $reload->has('meshPeers')));

    // Resources lives on Overview now (U36): the old tab redirects there.
    $this->actingAs($this->viewer)->get(route('servers.tab', [$server->public_id, 'resources']))
        ->assertRedirect("/servers/{$server->public_id}#charts");

    $this->actingAs($this->viewer)->get(route('servers.tab', [$server->public_id, 'network']))
        ->assertInertia(fn ($page) => $page->where('tab', 'network')
            ->has('mesh')
            ->has('measureLinks')
            ->missing('placement'));

    $this->actingAs($this->viewer)->get(route('servers.tab', [$server->public_id, 'settings']))
        ->assertInertia(fn ($page) => $page->where('tab', 'settings')
            ->has('placement')
            ->where('canUpdateRoles', false)
            ->where('canConfirmVolumeDeletion', false)
            ->missing('health')
            ->missing('meshPeers'));

    // Overview is the bare URL; unknown tabs don't exist.
    $this->actingAs($this->viewer)->get('/servers/'.$server->public_id.'/overview')->assertNotFound();
    $this->actingAs($this->viewer)->get('/servers/'.$server->public_id.'/bogus')->assertNotFound();
});

test('tabs of another team’s server are not found', function (): void {
    $foreign = Server::factory()->create();

    $this->actingAs($this->admin)->get(route('servers.tab', [$foreign->public_id, 'settings']))->assertNotFound();
});

test('the former Metrics tab of a server redirects to Resources with its query', function (): void {
    $server = Server::factory()->online()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->viewer)->get("/servers/{$server->public_id}/metrics?range=1h")
        ->assertStatus(301)
        ->assertRedirect("/servers/{$server->public_id}/resources?range=1h");

    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))
        ->get("/servers/{$server->public_id}/metrics")
        ->assertNotFound();
});

test('Resources folded into Overview: its URL lands on More charts with the range', function (): void {
    $server = Server::factory()->online()->create(['team_id' => $this->team->id]);

    $this->actingAs($this->viewer)->get("/servers/{$server->public_id}/resources?range=1h")
        ->assertRedirect("/servers/{$server->public_id}?range=1h#charts");

    $this->actingAs($this->viewer)->get("/servers/{$server->public_id}/resources")
        ->assertRedirect("/servers/{$server->public_id}#charts");
});

test('at a glance names the team’s servers the private network doesn’t reach yet (U36)', function (): void {
    $peerStatus = static fn (string $ip, array $peers): array => ['state' => 'connected', 'ipv4' => $ip, 'ipv6' => null, 'message' => null, 'checkedAt' => null, 'peers' => $peers];
    $peer = static fn (string $ip): array => ['ipv4' => $ip, 'online' => true, 'connection' => 'direct', 'relay' => null, 'lastHandshake' => null];

    $server = Server::factory()->online()->create(['team_id' => $this->team->id, 'name' => 'fra-1', 'mesh_ip' => '100.64.0.1']);
    Server::factory()->online()->create(['team_id' => $this->team->id, 'name' => 'fra-2', 'mesh_ip' => '100.64.0.2']);
    Server::factory()->create(['team_id' => $this->team->id, 'name' => 'home-box', 'status' => ServerStatus::Offline, 'mesh_ip' => null]);
    Server::factory()->create(['team_id' => $this->team->id, 'name' => 'gone', 'status' => ServerStatus::Revoked, 'mesh_ip' => '100.64.0.9']);
    Server::factory()->online()->create(['name' => 'other-team', 'mesh_ip' => '100.64.0.7']);

    // Before the first report: nobody is linked, so both team servers are named.
    $this->actingAs($this->viewer)->get(route('servers.show', $server->public_id))
        ->assertInertia(fn ($page) => $page
            ->missing('meshUnconnected')
            ->loadDeferredProps('mesh', fn ($reload) => $reload
                ->where('meshPeers', [])
                ->where('meshUnconnected', ['fra-2', 'home-box'])));

    // Linked to fra-2: only the home box is left.
    $server->forceFill(['mesh_status' => $peerStatus('100.64.0.1', [$peer('100.64.0.2')])])->save();

    $this->actingAs($this->viewer)->get(route('servers.show', $server->public_id))
        ->assertInertia(fn ($page) => $page
            ->loadDeferredProps('mesh', fn ($reload) => $reload
                ->has('meshPeers', 1)
                ->where('meshUnconnected', ['home-box'])));
});

test('the command that starts a server again goes only to people who may change it', function (): void {
    $server = Server::factory()->create(['team_id' => $this->team->id, 'status' => ServerStatus::Offline]);

    $this->actingAs($this->admin)->get(route('servers.show', $server->public_id))
        ->assertInertia(fn ($page) => $page->where('reconnectCommand', fn (string $command): bool => str_ends_with($command, '/install/server.sh | sudo sh')
            && ! str_contains($command, 'LR_JOIN_TOKEN')));

    $this->actingAs($this->viewer)->get(route('servers.show', $server->public_id))
        ->assertInertia(fn ($page) => $page->where('reconnectCommand', null));

    // The dashboard's own server runs the launchroom installer again.
    $home = Server::factory()->online()->create(['team_id' => $this->team->id, 'is_control_plane' => true]);

    $this->actingAs($this->admin)->get(route('servers.show', $home->public_id))
        ->assertInertia(fn ($page) => $page->where('reconnectCommand', InstallCommands::controlPlane()));

    $revoked = Server::factory()->create(['team_id' => $this->team->id, 'status' => ServerStatus::Revoked]);

    $this->actingAs($this->admin)->get(route('servers.show', $revoked->public_id))
        ->assertInertia(fn ($page) => $page->where('reconnectCommand', null));
});

test('one word for a server that stopped reporting: Offline, however long', function (): void {
    expect(ServerStatus::Unreachable->label())->toBe('Offline')
        ->and(ServerStatus::Offline->label())->toBe('Offline')
        ->and(ServerRole::Edge->label())->toBe('Serve traffic')
        ->and(ServerRole::Runtime->label())->toBe('Run apps');
});
