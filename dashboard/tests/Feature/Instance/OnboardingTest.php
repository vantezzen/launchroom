<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\DomainKind;
use App\Enums\Git\GitConnectionStatus;
use App\Enums\Git\GitProviderKind;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use Tests\Support\DeploymentUi;
use Tests\Support\FakeDns;
use Tests\Support\GitHubFake;
use Tests\Support\GitProviderFake;
use Tests\Support\Projects;

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->owner->forceFill(['is_instance_owner' => true])->save();
    $this->admin = memberOf($this->team, TeamRole::Admin);
});

function stepStatuses(array $steps): array
{
    return collect($steps)->mapWithKeys(fn (array $step): array => [$step['id'] => $step['status']])->all();
}

test('the checklist is the instance owner\'s or a server-managing team owner\'s, nobody else\'s', function (): void {
    $developer = memberOf($this->team, TeamRole::Developer);

    // Developers can't add servers: no checklist, no sidebar entry.
    $this->actingAs($developer)->get(route('onboarding.show'))->assertForbidden();
    $this->actingAs($developer)->patch(route('onboarding.update'), ['dismissed' => true])->assertForbidden();
    $this->actingAs($developer)->post(route('onboarding.two-factor.dismiss'))->assertForbidden();
    $this->actingAs($developer)->get(route('projects.index'))->assertInertia(fn ($page) => $page->where('onboardingProgress', null));

    // An admin may add servers: the team's checklist, without the platform domain.
    $this->actingAs($this->admin)->get(route('onboarding.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.scope', 'team')
            ->where('onboarding.steps', fn ($steps): bool => array_column($steps->all(), 'id') === ['server', 'project', 'github', 'backups', 'alerts'])
            ->where('onboarding.updates', null)
            ->where('onboarding.alerts.canSetUpEmail', false)
            ->where('onboarding.alerts.mailProviders', [])
            ->where('onboarding.alerts.outage', null)
            ->where('onboarding.serverReadiness', ['hasServer' => false, 'waitingForApproval' => 0, 'canAddServer' => true]));
    $this->actingAs($this->admin)->get(route('projects.index'))
        ->assertInertia(fn ($page) => $page->where('onboardingProgress', ['done' => 0, 'skipped' => 0, 'total' => 5, 'settled' => false, 'complete' => false, 'dismissed' => false]));

    // The platform domain stays the instance owner's.
    $this->actingAs($this->admin)->put(route('onboarding.domain'), ['appsDomain' => 'apps.example.com'])->assertForbidden();
    $this->actingAs($this->admin)->postJson(route('onboarding.domain.check'), ['domain' => 'apps.example.com'])->assertForbidden();
    $this->actingAs($this->admin)->post(route('onboarding.domain.confirm'), ['anyway' => true])->assertForbidden();

    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page->where('onboarding.scope', 'instance')->where('onboarding.steps', fn ($steps): bool => count($steps) === 6));
    $this->actingAs($this->owner)->get(route('projects.index'))
        ->assertInertia(fn ($page) => $page->where('onboardingProgress', ['done' => 0, 'skipped' => 0, 'total' => 6, 'settled' => false, 'complete' => false, 'dismissed' => false]));
});

test('a team owner\'s checklist counts the team\'s own servers and keeps its choices apart', function (): void {
    $other = Team::factory()->create();
    $teamOwner = memberOf($other, TeamRole::Owner);

    $this->actingAs($teamOwner)->get(route('onboarding.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.server', null)
            ->where('onboarding.serverReadiness.hasServer', false)
            ->where('onboarding.steps.0.status', 'pending'));
    // Fresh and without a server: lands on Get started after sign-in.
    $this->actingAs($teamOwner)->get(route('dashboard'))->assertRedirect(route('onboarding.show'));

    // Another team's server (the instance owner's) doesn't count.
    [$control] = Projects::server($this->team, ip: '203.0.113.7');
    $control->forceFill(['is_control_plane' => true])->save();
    [$own] = Projects::server($other, ip: '198.51.100.9');

    $this->actingAs($teamOwner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.server.id', $own->public_id)
            ->where('onboarding.freeWildcard', '*.198-51-100-9.sslip.io')
            ->where('onboarding.steps.0.status', 'done'));

    // The platform domain can't be skipped from a team's checklist; its skips are its own.
    $this->actingAs($teamOwner)->patch(route('onboarding.update'), ['skip' => 'domain'])->assertRedirect();
    $this->actingAs($teamOwner)->patch(route('onboarding.update'), ['skip' => 'github'])->assertRedirect();
    $this->actingAs($teamOwner)->patch(route('onboarding.update'), ['dismissed' => true])->assertRedirect(route('projects.index'));

    $stored = InstanceSettings::current()->onboarding;
    expect($stored?->skipped)->toBe([])
        ->and($stored?->dismissedAt)->toBeNull()
        ->and($stored?->forTeam($other->id)->skipped)->toBe(['github'])
        ->and($stored?->forTeam($other->id)->dismissedAt)->toBeString();

    $this->actingAs($teamOwner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page->where('onboarding.steps.2.status', 'skipped')->where('onboarding.progress.dismissed', true));
    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page->where('onboarding.progress.skipped', 0)->where('onboarding.progress.dismissed', false));
});

test('a team that deploys isn\'t sent back to its checklist', function (): void {
    $world = DeploymentUi::make();
    $admin = $world->member(TeamRole::Admin);

    // Its server is online and web is live: no sidebar entry, no redirect, the page still opens.
    $this->actingAs($admin)->get(route('projects.index'))->assertInertia(fn ($page) => $page->where('onboardingProgress', null));
    $this->actingAs($admin)->get(route('dashboard'))->assertRedirect(route('projects.index'));
    $this->actingAs($admin)->get(route('onboarding.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('onboarding.steps.0.status', 'done')->where('onboarding.steps.1.status', 'done'));
});

test('servers that stopped reporting are named for the hero', function (): void {
    [$control] = Projects::server($this->team, ip: '203.0.113.7');
    $control->forceFill(['is_control_plane' => true])->save();
    [$down] = Projects::server($this->team, ip: '203.0.113.8');
    $down->forceFill(['status' => ServerStatus::Unreachable, 'name' => 'hel-1'])->save();

    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.downServerCount', 1)
            ->where('onboarding.downServers.0.name', 'hel-1')
            ->where('onboarding.downServers.0.status', 'unreachable'));
});

test('steps are derived from real state', function (): void {
    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('onboarding')
            ->where('onboarding.server', null)
            ->where('onboarding.steps', fn ($steps): bool => stepStatuses($steps->all()) === ['server' => 'pending', 'project' => 'pending', 'domain' => 'pending', 'github' => 'pending', 'backups' => 'pending', 'alerts' => 'pending'])
            ->where('onboarding.canCreateProject', true));

    [$server] = Projects::server($this->team, ip: '203.0.113.7');
    $server->forceFill(['is_control_plane' => true])->save();
    GitHubFake::setUp();
    GitHubFake::installation(GitHubFake::app($this->team));
    Projects::create($this->team);
    InstanceSettings::current()->forceFill(['apps_domain' => 'apps.example.com', 'onboarding' => [
        'domainConfirmed' => ['domain' => 'apps.example.com', 'verified' => true, 'at' => now()->toIso8601ZuluString()],
    ]])->save();

    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.appsDomainVerified', true)
            ->where('onboarding.server.id', $server->public_id)
            ->where('onboarding.server.status', 'online')
            ->where('onboarding.serverAddress', '203.0.113.7')
            ->where('onboarding.edgeAddresses', ['203.0.113.7'])
            ->where('onboarding.freeWildcard', '*.203-0-113-7.sslip.io')
            ->where('onboarding.githubConnected', true)
            ->where('onboarding.githubAccount', fn (?string $account): bool => is_string($account) && $account !== '')
            ->where('onboarding.canConnectGitHub', true)
            ->where('onboarding.projectCount', 1)
            // A project alone isn't a live app (FirstAppTest covers the rest).
            ->where('onboarding.firstApp', null)
            ->where('onboarding.steps', fn ($steps): bool => stepStatuses($steps->all()) === ['server' => 'done', 'project' => 'pending', 'domain' => 'done', 'github' => 'done', 'backups' => 'pending', 'alerts' => 'pending'])
            ->where('onboarding.progress.done', 3));
});

test('a connected GitLab or Gitea account finishes the push step, one that isn\'t signed in doesn\'t', function (): void {
    GitProviderFake::connection($this->team, GitProviderKind::Gitea, GitConnectionStatus::Pending);
    $status = fn (): string => stepStatuses($this->actingAs($this->owner)->get(route('onboarding.show'))->viewData('page')['props']['onboarding']['steps'])['github'];

    expect($status())->toBe('pending');

    $connection = GitProviderFake::connection($this->team, GitProviderKind::Gitea, accountId: 8);

    expect($status())->toBe('done');
    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.githubConnected', false)
            ->where('onboarding.gitConnection', $connection->name)
            ->where('onboarding.gitProvider', 'gitea'));
});

test('steps follow the first-run journey: server, first app, your own domain, deploys on push, backups, alerts', function (): void {
    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.steps', fn ($steps): bool => array_column($steps->all(), 'id') === ['server', 'project', 'domain', 'github', 'backups', 'alerts'])
            ->where('onboarding.steps.5.skippable', true)
            ->where('onboarding.steps.1.skippable', false)
            ->where('onboarding.steps.4.skippable', true)
            ->where('githubManifest', null)
            ->where('onboarding.githubInstallUrl', null)
            ->where('onboarding.githubRepositories', 0));
});

test('steps can be skipped and the checklist dismissed', function (): void {
    $this->actingAs($this->owner)->patch(route('onboarding.update'), ['skip' => 'server'])->assertSessionHasErrors('skip');
    $this->actingAs($this->owner)->patch(route('onboarding.update'), ['skip' => 'backups'])->assertRedirect();
    $this->actingAs($this->owner)->patch(route('onboarding.update'), ['skip' => 'domain'])->assertRedirect();
    $this->actingAs($this->owner)->patch(route('onboarding.update'), ['unskip' => 'domain'])->assertRedirect();

    expect(InstanceSettings::current()->onboarding?->skipped)->toBe(['backups']);

    $this->actingAs($this->owner)->get(route('onboarding.show'))
        // A skipped step is not done (D109).
        ->assertInertia(fn ($page) => $page->where('onboarding.steps.4.status', 'skipped')->where('onboarding.progress.done', 0)->where('onboarding.progress.skipped', 1));

    $this->actingAs($this->owner)->patch(route('onboarding.update'), ['dismissed' => true])->assertRedirect(route('projects.index'));
    expect(InstanceSettings::current()->onboarding?->dismissedAt)->toBeString();
    $this->actingAs($this->owner)->get(route('dashboard'))->assertRedirect(route('projects.index'));
});

test('the platform domain is validated, audited and used for new generated domains', function (): void {
    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => 'not a domain'])->assertSessionHasErrors('appsDomain');
    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => 'foo.localhost'])->assertSessionHasErrors('appsDomain');
    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => '1-2-3-4.sslip.io'])->assertSessionHasErrors('appsDomain');
    config(['app.url' => 'https://dash.example.com']);
    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => 'dash.example.com'])->assertSessionHasErrors('appsDomain');

    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => '*.Apps.Example.com'])->assertRedirect();
    expect(InstanceSettings::current()->apps_domain)->toBe('apps.example.com')
        ->and(AuditEvent::query()->where('action', AuditAction::AppsDomainChanged->value)->latest('id')->first()?->meta)->toMatchArray(['to' => 'apps.example.com']);

    Projects::server($this->team);
    $web = Projects::image(Projects::create($this->team), 'web');
    expect($web->instances()->sole()->domains()->sole()->hostname)->toBe('web-production.shop.apps.example.com');

    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => null])->assertRedirect();
    expect(InstanceSettings::current()->apps_domain)->toBeNull();
    $this->actingAs($this->owner)->put(route('onboarding.domain'), [])->assertSessionHasErrors('appsDomain');
});

test('saving the platform domain keeps the address step open until Continue after the DNS check', function (): void {
    Projects::server($this->team, [ServerRole::Edge, ServerRole::Runtime], ip: '203.0.113.7');
    $domainStatus = fn (): string => collect($this->actingAs($this->owner)->get(route('onboarding.show'))->viewData('page')['props']['onboarding']['steps'])->firstWhere('id', 'domain')['status'];

    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => 'apps.example.com'])->assertRedirect();
    expect($domainStatus())->toBe('pending');

    // Continue needs a passing check...
    $this->actingAs($this->owner)->post(route('onboarding.domain.confirm'))->assertSessionHasErrors('appsDomain');
    expect($domainStatus())->toBe('pending');

    // ...once DNS points here, Continue records it as verified.
    FakeDns::set('*.apps.example.com', ['203.0.113.7']);
    $this->actingAs($this->owner)->post(route('onboarding.domain.confirm'))->assertSessionHasNoErrors()->assertRedirect();
    expect($domainStatus())->toBe('done')
        ->and(InstanceSettings::current()->onboarding?->domainConfirmed?->toArray())->toMatchArray(['domain' => 'apps.example.com', 'verified' => true]);

    // Another domain reopens the step.
    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => 'apps.example.org'])->assertRedirect();
    expect($domainStatus())->toBe('pending');
});

test('"Continue anyway" finishes the address step without verified DNS', function (): void {
    $this->actingAs($this->owner)->post(route('onboarding.domain.confirm'), ['anyway' => true])->assertSessionHasErrors('appsDomain');

    $this->actingAs($this->owner)->put(route('onboarding.domain'), ['appsDomain' => 'apps.example.com'])->assertRedirect();
    $this->actingAs($this->owner)->post(route('onboarding.domain.confirm'), ['anyway' => true])->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.steps', fn ($steps): bool => stepStatuses($steps->all())['domain'] === 'done')
            ->where('onboarding.appsDomainVerified', false));

    $this->actingAs($this->admin)->post(route('onboarding.domain.confirm'), ['anyway' => true])->assertForbidden();
});

test('a platform domain set before the DNS check existed keeps its step done', function (): void {
    InstanceSettings::current()->forceFill(['apps_domain' => 'apps.example.com', 'onboarding' => null])->save();
    $migration = require database_path('migrations/2026_12_05_100000_confirm_existing_apps_domain.php');
    $migration->up();

    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.steps', fn ($steps): bool => stepStatuses($steps->all())['domain'] === 'done')
            ->where('onboarding.appsDomainVerified', null));
});

test('the wildcard DNS check resolves a random name under the domain and compares with the edge', function (): void {
    [$server] = Projects::server($this->team, [ServerRole::Edge, ServerRole::Runtime], ip: '203.0.113.7');

    $this->actingAs($this->owner)->postJson(route('onboarding.domain.check'), ['domain' => 'apps.example.com'])
        ->assertOk()
        ->assertJson(['status' => 'missing', 'expected' => ['203.0.113.7']]);

    expect(FakeDns::current()->queried[0])->toMatch('/^lr-check-[0-9a-f]{8}\.apps\.example\.com$/');

    FakeDns::set('*.apps.example.com', ['203.0.113.7']);
    $this->actingAs($this->owner)->postJson(route('onboarding.domain.check'), ['domain' => '*.apps.example.com'])
        ->assertOk()
        ->assertJson(['status' => 'ok', 'addresses' => ['203.0.113.7'], 'message' => 'The wildcard record points at your server (203.0.113.7).']);

    FakeDns::set('*.apps.example.com', ['198.51.100.1']);
    $this->actingAs($this->owner)->postJson(route('onboarding.domain.check'), ['domain' => 'apps.example.com'])
        ->assertJson(['status' => 'mismatch']);

    $this->actingAs($this->owner)->postJson(route('onboarding.domain.check'), ['domain' => 'http://169.254.169.254/'])->assertStatus(422);
    $this->actingAs($this->owner)->postJson(route('onboarding.domain.check'), ['domain' => 'x.localhost'])->assertStatus(422);
});

test('realtime client settings are shared with signed-in users only, public values only', function (): void {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'public-key',
        'broadcasting.connections.reverb.secret' => 'very-secret',
        'launchroom.realtime.port' => '443',
        'launchroom.realtime.scheme' => 'https',
    ]);

    $this->get(route('login'))->assertInertia(fn ($page) => $page->where('realtime', null));

    $response = $this->actingAs($this->admin)->get(route('projects.index'));
    $member = $this->admin->memberships()->where('team_id', $this->admin->current_team_id)->value('public_id');
    $response->assertInertia(fn ($page) => $page->where('realtime', ['key' => 'public-key', 'host' => null, 'port' => 443, 'scheme' => 'https', 'member' => $member]));
    expect($response->getContent())->not->toContain('very-secret');

    config(['broadcasting.default' => 'null']);
    $this->actingAs($this->admin)->get(route('projects.index'))->assertInertia(fn ($page) => $page->where('realtime', null));
});

test('a user without a current team gets an empty checklist instead of an error', function (): void {
    $owner = User::factory()->withTwoFactor()->create();
    $owner->forceFill(['is_instance_owner' => true])->save();

    $this->actingAs($owner)->get(route('onboarding.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('onboarding.canCreateProject', false)->where('onboarding.projectCount', 0));
});

test('skipped steps stay optional: the ring counts done steps, the checklist settles, then What\'s next', function (): void {
    [$server] = Projects::server($this->team, ip: '203.0.113.7');
    $server->forceFill(['is_control_plane' => true])->save();
    InstanceSettings::current()->forceFill(['onboarding' => ['skipped' => ['github', 'domain', 'backups', 'alerts']]])->save();

    // The first app isn't live yet: not settled, owners still land here.
    $this->actingAs($this->owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.progress', ['done' => 1, 'skipped' => 4, 'total' => 6, 'settled' => false, 'complete' => false, 'dismissed' => false]));
    $this->actingAs($this->owner)->get(route('dashboard'))->assertRedirect(route('onboarding.show'));
});

test('only skipped steps left: settled, not complete, and the redirect stops', function (): void {
    $world = DeploymentUi::make();
    $owner = $world->member(TeamRole::Owner);
    $owner->forceFill(['is_instance_owner' => true])->save();
    $world->server->forceFill(['is_control_plane' => true])->save();
    InstanceSettings::current()->forceFill(['onboarding' => ['skipped' => ['github', 'domain', 'backups', 'alerts']]])->save();

    $this->actingAs($owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page
            ->where('onboarding.progress', ['done' => 2, 'skipped' => 4, 'total' => 6, 'settled' => true, 'complete' => false, 'dismissed' => false])
            // web has only its generated address, and the owner is alone in the team.
            ->where('onboarding.whatsNext', ['customDomain' => true, 'invite' => true]));
    $this->actingAs($owner)->get(route('dashboard'))->assertRedirect(route('projects.index'));

    // A custom domain and a teammate later: nothing left to suggest.
    $world->web->instances()->sole()->domains()->create(['team_id' => $world->team->id, 'hostname' => 'shop.example.com', 'kind' => DomainKind::Custom]);
    $world->member(TeamRole::Developer);

    $this->actingAs($owner)->get(route('onboarding.show'))
        ->assertInertia(fn ($page) => $page->where('onboarding.whatsNext', ['customDomain' => false, 'invite' => false]));
});
