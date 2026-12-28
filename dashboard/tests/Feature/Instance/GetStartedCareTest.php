<?php

declare(strict_types=1);

use App\Enums\Alerts\AlertChannelKind;
use App\Enums\DaemonFeature;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Alerts\AlertChannel;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Queries\HandledForYou;
use Illuminate\Support\Facades\Http;
use Tests\Support\Alerts;
use Tests\Support\Backups;
use Tests\Support\DeploymentUi;
use Tests\Support\GitHubFake;
use Tests\Support\Projects;

/*
| D181: after Get started, launchroom can be left alone. Alerts with a test,
| automatic updates next to the backup they need, and who reports an outage.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Alerts::fakeDns();
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
    config(['app.url' => 'https://dash.example.com', 'mail.default' => 'array']);
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->owner->forceFill(['is_instance_owner' => true])->save();
});

function getStarted(User $user): array
{
    return test()->actingAs($user)->get(route('onboarding.show'))->assertOk()->viewData('page')['props']['onboarding'];
}

function careStep(User $user, string $id): string
{
    return collect(getStarted($user)['steps'])->firstWhere('id', $id)['status'];
}

/** Backups of the team and of launchroom, with the recovery kit saved. */
function completeBackups(Team $team, User $owner): void
{
    Backups::fakeEnvironment();
    Backups::destination($team, $owner);
    Backups::destination(null, $owner);
    InstanceSettings::current()->forceFill(['recovery_public_key' => 'x25519:'.base64_encode(random_bytes(32)), 'recovery_kdf' => ['salt' => 'x'], 'recovery_passphrase_set_at' => now(), 'recovery_kit_confirmed_at' => now()])->save();
}

test('adding a channel in Get started sends a test, and the step is done once it arrived', function (): void {
    $this->actingAs($this->owner)->post(route('notifications.channels.store'), ['kind' => 'slack', 'secretUrl' => Alerts::SLACK, 'sendTest' => true])
        ->assertSessionHasNoErrors();
    expect(session('inertia.flash_data.alertTestResult'))->toMatchArray(['ok' => true]);

    Http::assertSentCount(1);
    expect(careStep($this->owner, 'alerts'))->toBe('done')
        ->and(getStarted($this->owner)['alerts']['channels'][0]['lastDeliveryOk'])->toBeTrue();
});

test('a channel that was never tested or never worked leaves the step open', function (): void {
    $channel = Alerts::channel($this->team, $this->owner);
    expect(careStep($this->owner, 'alerts'))->toBe('pending');

    $channel->recordDelivery(false, 'Slack answered 404.');
    expect(careStep($this->owner, 'alerts'))->toBe('pending');

    $channel->recordDelivery(true);
    expect(careStep($this->owner, 'alerts'))->toBe('done');

    AlertChannel::query()->update(['enabled' => false]);
    expect(careStep($this->owner, 'alerts'))->toBe('pending');
});

test('an email channel counts only while launchroom can send email, which instance owners set up in the step', function (): void {
    Alerts::channel($this->team, $this->owner, AlertChannelKind::Email)->recordDelivery(true);

    $alerts = getStarted($this->owner)['alerts'];
    expect(careStep($this->owner, 'alerts'))->toBe('pending')
        ->and($alerts['mailConfigured'])->toBeFalse()
        ->and($alerts['canSetUpEmail'])->toBeTrue()
        ->and(array_column($alerts['mailProviders'], 'id'))->toContain('resend', 'smtp');

    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'relay.example.com']);
    expect(careStep($this->owner, 'alerts'))->toBe('done')
        ->and(getStarted($this->owner)['alerts']['mailProviders'])->toBe([]);
});

test('someone without the rights sees whom to ask', function (): void {
    $developer = memberOf($this->team, TeamRole::Developer);
    $developer->forceFill(['is_instance_owner' => true])->save();

    expect(getStarted($developer))
        ->alerts->canManage->toBeFalse()
        ->alerts->mailProviders->toBe([])
        ->canManageBackups->toBeFalse();
});

test('a lone server gets the address for an outside monitor; a second server covers it', function (): void {
    [$server] = Projects::server($this->team, ip: '203.0.113.7');
    $server->forceFill(['is_control_plane' => true, 'name' => 'fra-1'])->save();

    expect(getStarted($this->owner)['alerts']['outage'])
        ->serverName->toBe('fra-1')
        ->outsideServerName->toBeNull()
        ->monitorUrl->toEndWith('/up/ready');
    $this->actingAs($this->owner)->get(route('notifications.edit'))
        ->assertInertia(fn ($page) => $page->where('outage.outsideServerName', null));

    [$second] = Projects::server($this->team, ip: '203.0.113.8');
    $second->forceFill(['name' => 'hel-1', 'status' => ServerStatus::Online, 'daemon_features' => [DaemonFeature::Watchdog->value]])->save();
    expect(getStarted($this->owner)['alerts']['outage']['outsideServerName'])->toBe('hel-1');

    // Only for people who can act on it.
    $admin = memberOf($this->team, TeamRole::Admin);
    $this->actingAs($admin)->get(route('notifications.edit'))->assertInertia(fn ($page) => $page->where('outage', null));
});

test('the backups step also asks about automatic updates once their backup exists', function (): void {
    expect(getStarted($this->owner)['updates'])->canAutoUpdate->toBeFalse();

    completeBackups($this->team, $this->owner);
    expect(getStarted($this->owner))
        ->updates->canAutoUpdate->toBeTrue()
        ->backupDestinationName->toBe('Primary')
        ->and(careStep($this->owner, 'backups'))->toBe('pending');

    // Going on with manual updates is an answer too.
    $this->actingAs($this->owner)->patch(route('onboarding.update'), ['manualUpdates' => true])->assertRedirect();
    expect(careStep($this->owner, 'backups'))->toBe('done');

    InstanceSettings::current()->forceFill(['onboarding' => null, 'auto_update' => true])->save();
    expect(careStep($this->owner, 'backups'))->toBe('done');
});

test('installs that finished Get started before are not sent back to it', function (array $skipped, bool $everythingDone): void {
    $world = DeploymentUi::make();
    $owner = $world->member(TeamRole::Owner);
    $owner->forceFill(['is_instance_owner' => true])->save();
    $world->server->forceFill(['is_control_plane' => true])->save();
    InstanceSettings::current()->forceFill(['apps_domain' => 'apps.example.com', 'onboarding' => [
        'skipped' => $skipped,
        'domainConfirmed' => ['domain' => 'apps.example.com', 'verified' => true, 'at' => now()->toIso8601ZuluString()],
    ]])->save();

    if ($everythingDone) {
        GitHubFake::setUp();
        GitHubFake::installation(GitHubFake::app($world->team));
        completeBackups($world->team, $owner);
    }

    (require database_path('migrations/2027_06_29_110000_keep_finished_get_started_finished.php'))->up();

    $progress = getStarted($owner)['progress'];
    expect($progress['settled'])->toBeTrue()
        ->and($progress['dismissed'])->toBe($everythingDone);
    $this->actingAs($owner)->get(route('dashboard'))->assertRedirect(route('projects.index'));
})->with([
    'with skipped steps' => [['github', 'backups'], false],
    'with every step done' => [[], true],
]);

test('a checklist still under way shows the new steps', function (): void {
    InstanceSettings::current()->forceFill(['onboarding' => ['skipped' => ['github']]])->save();

    (require database_path('migrations/2027_06_29_110000_keep_finished_get_started_finished.php'))->up();

    expect(InstanceSettings::current()->onboarding?->skipped)->toBe(['github'])
        ->and(careStep($this->owner, 'alerts'))->toBe('pending');
});

test('System status says where alerts go and how updates install', function (): void {
    $rows = fn (User $user) => collect(resolve(HandledForYou::class)->for($this->team, $user)->rows)->keyBy('key');

    expect($rows($this->owner)['alerts']->action)->toBe('Add a channel')
        ->and($rows($this->owner)['updates']->sentence)->toBe('New releases wait until you install them.')
        ->and($rows(memberOf($this->team, TeamRole::Viewer))->keys())->not->toContain('alerts', 'updates');

    Alerts::channel($this->team, $this->owner);
    expect($rows($this->owner)['alerts']->sentence)->toBe('Problems are sent to Slack.');
});
