<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Server;
use App\Models\ServerEnrollment;
use App\Models\Team;
use App\Models\User;
use App\Support\InstallCommands;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeDaemon;

/*
| Add server (docs/08 §3.9, D116): the wizard stores the kind of machine,
| and the waiting page shows the command for it: Linux runs the installer
| through sudo (env carries the variables past sudo's reset), a Mac as its
| user. The join token is shown once.
*/

beforeEach(function (): void {
    $this->team = Team::factory()->create();
    $this->admin = memberOf($this->team, TeamRole::Admin);
});

/** The join token and dashboard key out of a server command. */
function commandParts(string $command): array
{
    preg_match('/LR_JOIN_TOKEN=(\S+) LR_CP_KEY=(\S+) LR_CONTROL_PLANE_URL=(\S+) sh$/', $command, $m);

    return ['token' => $m[1] ?? '', 'key' => $m[2] ?? '', 'url' => $m[3] ?? ''];
}

test('adding a server issues a join token shown once, as a Linux and a Mac command', function (): void {
    $this->actingAs($this->admin)->get(route('servers.create'))->assertOk();

    $response = $this->actingAs($this->admin)
        ->post(route('servers.enrollments.store'), ['roles' => ['runtime', 'build'], 'name' => 'Home box']);

    $enrollment = ServerEnrollment::query()->sole();
    $response->assertRedirect(route('servers.enrollments.show', $enrollment->public_id));
    $url = rtrim(config()->string('app.url'), '/');

    $this->get(route('servers.enrollments.show', $enrollment->public_id))
        ->assertInertia(fn ($page) => $page->component('servers/enrollment')
            ->where('commands.linux', function (string $command) use ($enrollment, $url): bool {
                $parts = commandParts($command);

                return str_starts_with($command, "curl -fsSL {$url}/install/server.sh | sudo env LR_JOIN_TOKEN=")
                    && hash('sha256', $parts['token']) === $enrollment->token_hash
                    && str_starts_with($parts['key'], 'ed25519:')
                    && $parts['url'] === $url;
            })
            ->where('commands.mac', fn (string $command): bool => str_starts_with($command, "curl -fsSL {$url}/install/server.sh | env LR_JOIN_TOKEN=")
                && ! str_contains($command, 'sudo')
                && hash('sha256', commandParts($command)['token']) === $enrollment->token_hash)
            ->where('enrollment.roles', ['runtime', 'build'])
            ->where('enrollment.server', null));

    // The token is gone on the next view (only its hash is stored).
    $this->get(route('servers.enrollments.show', $enrollment->public_id))
        ->assertInertia(fn ($page) => $page->where('commands', null));

    expect(AuditEvent::query()->where('action', AuditAction::ServerEnrollmentCreated->value)->count())->toBe(1);
});

test('the kind of machine is stored with the enrollment and shown on the waiting step', function (): void {
    $this->actingAs($this->admin)->get(route('servers.create'))
        ->assertInertia(fn ($page) => $page->component('servers/create')->where('serverCount', 0));

    $this->actingAs($this->admin)
        ->post(route('servers.enrollments.store'), ['roles' => ['build'], 'machine' => 'mac'])
        ->assertRedirect(route('servers.enrollments.show', ServerEnrollment::query()->sole()->public_id));

    $enrollment = ServerEnrollment::query()->sole();
    expect($enrollment->machine)->toBe('mac');

    // From the stored value, not the URL (the page used to carry it as ?machine=).
    $this->actingAs($this->admin)->get(route('servers.enrollments.show', ['enrollment' => $enrollment->public_id, 'machine' => 'cloud']))
        ->assertInertia(fn ($page) => $page->where('machine', 'mac')->where('canApprove', false));

    $this->actingAs($this->admin)
        ->post(route('servers.enrollments.store'), ['roles' => ['build'], 'machine' => 'toaster'])
        ->assertSessionHasErrors('machine');
    expect(ServerEnrollment::query()->count())->toBe(1);
});

test('an enrollment from before the machine was stored shows no kind', function (): void {
    $enrollment = ServerEnrollment::query()->create([
        'team_id' => $this->team->id,
        'token_hash' => str_repeat('a', 64),
        'roles' => ['runtime'],
        'expires_at' => now()->subMinute(),
    ]);

    $this->actingAs($this->admin)->get(route('servers.enrollments.show', $enrollment->public_id))
        ->assertInertia(fn ($page) => $page->where('machine', null)->where('enrollment.expired', true)->where('commands', null));
});

test('every install command the dashboard shows runs the installers of launchroom and Linux servers through sudo', function (): void {
    $installer = config()->string('launchroom.install.installer_url');

    expect(InstallCommands::controlPlane())->toBe("curl -fsSL {$installer} | sudo sh")
        ->and(InstallCommands::controlPlane('--restore'))->toBe("curl -fsSL {$installer} | sudo sh -s -- --restore")
        ->and(InstallCommands::server('https://dash.example.com', 'lr_jt_abc', 'ed25519:k'))
        ->toBe('curl -fsSL https://dash.example.com/install/server.sh | sudo env LR_JOIN_TOKEN=lr_jt_abc LR_CP_KEY=ed25519:k LR_CONTROL_PLANE_URL=https://dash.example.com sh')
        ->and(InstallCommands::serverOnMac('https://dash.example.com', 'lr_jt_abc', 'ed25519:k'))
        ->toBe('curl -fsSL https://dash.example.com/install/server.sh | env LR_JOIN_TOKEN=lr_jt_abc LR_CP_KEY=ed25519:k LR_CONTROL_PLANE_URL=https://dash.example.com sh')
        // The CLI installs into the user's home: no sudo.
        ->and(InstallCommands::cli())->not->toContain('sudo');
});

test('the dashboard’s own server is named after its host, like every other server', function (): void {
    $owner = User::factory()->instanceOwner()->create();
    Team::factory()->withMember($owner, TeamRole::Owner)->create();

    Artisan::call('launchroom:servers:bootstrap-local');
    $token = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR)['token'];

    $daemon = new FakeDaemon;
    $daemon->send($this, 'POST', '/daemon/v1/enroll', $daemon->enrollBody($token))->assertCreated();

    expect(Server::query()->sole())
        ->is_control_plane->toBeTrue()
        ->name->toBe('server-1');
});
