<?php

declare(strict_types=1);

use App\Actions\Alerts\RaiseAlert;
use App\Actions\AppUpdates\CheckAppUpdates;
use App\Data\Alerts\AlertSignal;
use App\Enums\Alerts\AlertRule;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Alerts\Alert;
use App\Models\Membership;
use App\Models\Server;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Queries\ProjectSummaries;
use App\Queries\TeamAttention;
use App\Queries\TeamWelcome;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AppUpdates;
use Tests\Support\Backups;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| The projects page (docs/08 §13, U26, U06): "Needs attention" as three rows and a
| count, nothing older than a week, app updates as one row; whether the team
| has a server; the one-time welcome for a member who joined.
*/

beforeEach(fn () => Projects::useTestKek());

function downServers(Team $team, int $count, int $daysAgo = 0): void
{
    for ($i = 0; $i < $count; $i++) {
        $server = Server::factory()->online()->create(['team_id' => $team->id, 'name' => "down-{$i}"]);
        $server->forceFill(['status' => ServerStatus::Unreachable, 'last_seen_at' => now()->subDays($daysAgo)])->save();
    }
}

function backupAlert(Team $team, string $subject, int $daysAgo): void
{
    resolve(RaiseAlert::class)->handle(new AlertSignal(team: $team, rule: AlertRule::BackupFailed, subject: $subject,
        title: "Backup {$subject} failed", summary: 'Failed.'));
    Alert::query()->where('team_id', $team->id)->where('subject_key', $subject)->update(['opened_at' => now()->subDays($daysAgo)]);
}

test('everything above the project cards comes in the first response, nothing deferred', function (): void {
    // "Needs attention" and "Recent deployments" sit above the cards: loading them
    // later moved the cards under the pointer (layout shift).
    $world = DeploymentUi::make();
    downServers($world->team, 1);

    $response = $this->actingAs($world->member(TeamRole::Viewer))->get(route('projects.index'))->assertOk();

    expect($response->viewData('page')['deferredProps'] ?? [])->toBe([]);
    $response->assertInertia(fn (Assert $page): Assert => $page
        ->has('attention.items', 1)
        ->has('recentDeployments')
        ->has('projects', 1)
        ->etc());
});

test('Needs attention shows three rows and counts the rest', function (): void {
    $world = DeploymentUi::make();
    downServers($world->team, 5);
    $viewer = $world->member(TeamRole::Viewer);

    $summary = resolve(TeamAttention::class)->summary($world->team, $viewer, resolve(ProjectSummaries::class)->for($world->team));

    expect($summary->items)->toHaveCount(TeamAttention::ROWS)
        ->and($summary->more)->toBe(2);

    // The app updates row always shows, after the three, and is never counted in "more".
    Backups::fakeEnvironment();
    AppUpdates::fakeDns();
    AppUpdates::fakeHub(['v6.2.0', 'v6.3.0']);
    [$team, , $instance] = AppUpdates::listmonk();
    resolve(CheckAppUpdates::class)->handle($instance->id);
    downServers($team, 5);
    $withUpdate = resolve(TeamAttention::class)->summary($team, memberOf($team, TeamRole::Viewer), []);

    expect(collect($withUpdate->items)->pluck('kind')->all())->toBe(['server', 'server', 'server', 'update'])
        ->and($withUpdate->more)->toBe(2);

    $this->actingAs($viewer)
        ->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('attention.items', 3)
            ->where('attention.more', 2)
            ->etc());
});

test('problems older than a week are left to Activity, servers that are down stay', function (): void {
    $world = DeploymentUi::make();
    backupAlert($world->team, 'backup:old', 10);
    backupAlert($world->team, 'backup:recent', 2);
    downServers($world->team, 1, daysAgo: 26);

    $items = collect(resolve(TeamAttention::class)->for($world->team, $world->member(TeamRole::Viewer), resolve(ProjectSummaries::class)->for($world->team)));

    expect($items->where('kind', 'backup')->pluck('title')->all())->toBe(['Backup backup:recent failed'])
        ->and($items->where('kind', 'server')->pluck('title')->all())->toBe(['down-0 is offline']);
});

test('a team without a server says so, with Add a server only for who may', function (): void {
    $team = Team::factory()->create();
    $owner = memberOf($team, TeamRole::Owner);
    $developer = memberOf($team, TeamRole::Developer);

    $this->actingAs($owner)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('serverReadiness', ['hasServer' => false, 'waitingForApproval' => 0, 'canAddServer' => true])
            ->etc());

    $this->actingAs($developer)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('serverReadiness.hasServer', false)
            ->where('serverReadiness.canAddServer', false)
            ->etc());

    Server::factory()->create(['team_id' => $team->id, 'status' => ServerStatus::PendingApproval]);

    $this->actingAs($owner)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('serverReadiness.hasServer', false)
            ->where('serverReadiness.waitingForApproval', 1)
            ->etc());

    Server::factory()->online()->create(['team_id' => $team->id]);

    $this->actingAs($owner)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page->where('serverReadiness.hasServer', true)->etc());
});

/** A member who joined $team through an accepted invitation $daysAgo. */
function invitedMember(Team $team, TeamRole $role, User $inviter, int $daysAgo = 0): User
{
    $user = memberOf($team, $role);
    Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->update(['created_at' => now()->subDays($daysAgo)]);
    TeamInvitation::query()->create([
        'team_id' => $team->id, 'email' => strtoupper($user->email), 'role' => $role, 'invited_by' => $inviter->id,
        'token_hash' => hash('sha256', random_bytes(8)), 'expires_at' => now()->addDay(),
    ])->forceFill(['accepted_at' => now()->subDays($daysAgo)])->save();

    return $user;
}

test('a member who just joined is welcomed once, with starting points their role allows', function (): void {
    $world = DeploymentUi::make();
    $owner = memberOf($world->team, TeamRole::Owner);
    $owner->forceFill(['name' => 'Mara'])->save();
    $developer = invitedMember($world->team, TeamRole::Developer, $owner);

    $this->actingAs($developer)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('welcome.teamName', $world->team->name)
            ->where('welcome.line', 'Mara added you as a developer. You deploy and edit projects.')
            ->where('welcome.canCreateProject', true)
            ->where('welcome.projectName', 'shop')
            ->where('welcome.projectHref', route('projects.canvas', $world->envArgs(), absolute: false))
            ->etc());

    $this->actingAs($developer)->delete(route('projects.welcome.dismiss'))->assertRedirect();

    $this->actingAs($developer)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page->where('welcome', null)->etc());

    // Dismissing is per member: another new member still sees it.
    $viewer = invitedMember($world->team, TeamRole::Viewer, $owner);
    $this->actingAs($viewer)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('welcome.line', 'Mara added you as a viewer. You can see everything without changing it.')
            ->where('welcome.canCreateProject', false)
            ->etc());
});

test('creators, members without an invitation and members of weeks ago are not welcomed', function (): void {
    $world = DeploymentUi::make();
    $inviter = memberOf($world->team, TeamRole::Owner);
    $old = invitedMember($world->team, TeamRole::Developer, $inviter, daysAgo: TeamWelcome::DAYS + 1);
    $direct = memberOf($world->team, TeamRole::Developer);

    foreach ([$inviter, $old, $direct] as $user) {
        $this->actingAs($user)->get(route('projects.index'))
            ->assertInertia(fn (Assert $page): Assert => $page->where('welcome', null)->etc());
    }

    expect(TeamWelcome::line(TeamRole::Admin, null))->toBe('You joined as an admin. You manage servers, members, backups and projects.');
});
