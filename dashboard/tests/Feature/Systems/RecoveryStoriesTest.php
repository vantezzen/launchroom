<?php

declare(strict_types=1);

use App\Data\Activity\ActivityFiltersData;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\Recoveries\RecoveryKind;
use App\Enums\Recoveries\RecoveryStatus;
use App\Enums\Recoveries\RecoveryStoryKind;
use App\Models\Deployment;
use App\Models\Placement;
use App\Models\Recoveries\Recovery;
use App\Models\ServiceInstance;
use App\Queries\RecoveryStories;
use App\Queries\TeamActivity;
use Illuminate\Support\Facades\Date;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
| D167, docs/08 §26: a live container that stopped responding or crashed
| and ran again after a restart becomes one finished story, in the Handled
| for you view and in Activity. Healing without a restart, rollouts and
| crash loops never do.
*/

beforeEach(fn () => Projects::useTestKek());

/**
 * @param  array<string, mixed>  $event
 */
function recoveryEvent(DeploymentUi $world, Placement $placement, string $kind, int $seq, int $secondsAgo, array $event = []): void
{
    Projects::report($world->server, events: [[
        'workload' => $placement->workload_id,
        'kind' => $kind,
        'at' => now()->subSeconds($secondsAgo)->utc()->format('Y-m-d\TH:i:s\Z'),
        'seq' => $seq,
        ...$event,
    ]]);
}

function livePlacement(DeploymentUi $world): Placement
{
    $instance = ServiceInstance::query()->where('environment_id', $world->production->id)->where('service_id', $world->web->id)->sole();

    return Placement::query()->where('deployment_id', $instance->active_deployment_id)->sole();
}

test('a liveness restart that brings the container back is a finished story', function (): void {
    $this->freezeSecond();
    $world = DeploymentUi::make();
    $placement = livePlacement($world);

    recoveryEvent($world, $placement, 'health_failing', 1, 600, ['failures' => 3]);
    recoveryEvent($world, $placement, 'restarted', 2, 300, ['reason' => 'health', 'message' => 'health check failing for 5m0s: connection refused']);
    recoveryEvent($world, $placement, 'health_passing', 3, 292);

    $recovery = Recovery::query()->sole();

    expect($recovery->status)->toBe(RecoveryStatus::Recovered)
        ->and($recovery->kind)->toBe(RecoveryKind::Unresponsive)
        ->and($recovery->backAfterSeconds())->toBe(8);

    $stories = resolve(RecoveryStories::class)->for($world->team, now()->subDays(7));

    expect($stories)->toHaveCount(1)
        ->and($stories[0]->kind)->toBe(RecoveryStoryKind::Unresponsive)
        ->and($stories[0]->title)->toBe('web stopped responding')
        ->and($stories[0]->outcome)->toBe('Restarted, back in 8 seconds.')
        ->and($stories[0]->at->getTimestamp())->toBe(now()->subSeconds(600)->getTimestamp());

    $entry = collect(resolve(TeamActivity::class)->get($world->team->id, new ActivityFiltersData(kind: 'recoveries')))->sole();

    expect($entry->kind)->toBe('recovery')
        ->and($entry->actor)->toBeNull()
        ->and($entry->title)->toBe('restarted web in production')
        ->and($entry->detail)->toBe('It stopped responding and was back 8 seconds after the restart.');
});

test('a story counts only once the container kept running for two minutes', function (): void {
    $this->freezeSecond();
    $world = DeploymentUi::make();
    $placement = livePlacement($world);

    recoveryEvent($world, $placement, 'health_failing', 1, 60);
    recoveryEvent($world, $placement, 'restarted', 2, 30, ['reason' => 'health']);
    recoveryEvent($world, $placement, 'health_passing', 3, 20);

    expect(resolve(RecoveryStories::class)->for($world->team, now()->subDays(7)))->toBe([]);

    Date::setTestNow(now()->addMinutes(3));

    expect(resolve(RecoveryStories::class)->count($world->team, now()->subDays(7)))->toBe(1);
});

test('a health check that passes again without a restart leaves no story', function (): void {
    $this->freezeSecond();
    $world = DeploymentUi::make();
    $placement = livePlacement($world);

    recoveryEvent($world, $placement, 'health_failing', 1, 600);
    recoveryEvent($world, $placement, 'health_passing', 2, 590);

    expect(Recovery::query()->count())->toBe(0);
});

test('a crash that Docker restarts is a story with what the exit meant', function (): void {
    $this->freezeSecond();
    $world = DeploymentUi::make();
    $placement = livePlacement($world);

    recoveryEvent($world, $placement, 'exited', 1, 600, ['exitCode' => 137, 'oomKilled' => true]);
    recoveryEvent($world, $placement, 'restarted', 2, 597, ['restarts' => 1]);
    recoveryEvent($world, $placement, 'health_passing', 3, 590);

    $story = resolve(RecoveryStories::class)->for($world->team, now()->subDays(7))[0];

    expect($story->kind)->toBe(RecoveryStoryKind::Crashed)
        ->and($story->title)->toBe('web crashed (ran out of memory)')
        ->and($story->outcome)->toBe('Restarted, back in 10 seconds.');
});

test('a crash loop relapses and is not a story', function (): void {
    $this->freezeSecond();
    $world = DeploymentUi::make();
    $placement = livePlacement($world);

    recoveryEvent($world, $placement, 'exited', 1, 600, ['exitCode' => 1]);
    recoveryEvent($world, $placement, 'restarted', 2, 598, ['restarts' => 1]);
    recoveryEvent($world, $placement, 'exited', 3, 590, ['exitCode' => 1]);
    recoveryEvent($world, $placement, 'restarted', 4, 585, ['restarts' => 2]);
    recoveryEvent($world, $placement, 'exited', 5, 580, ['exitCode' => 1]);

    expect(Recovery::query()->count())->toBe(1)
        ->and(Recovery::query()->sole()->status)->toBe(RecoveryStatus::Relapsed)
        ->and(resolve(RecoveryStories::class)->count($world->team, now()->subDays(7)))->toBe(0);
});

test('containers launchroom stops itself and exits it caused are no story', function (): void {
    $this->freezeSecond();
    $world = DeploymentUi::make();
    $placement = livePlacement($world);

    recoveryEvent($world, $placement, 'health_failing', 1, 600);
    recoveryEvent($world, $placement, 'stopped', 2, 590, ['reason' => 'spec_changed']);
    recoveryEvent($world, $placement, 'exited', 3, 580, ['exitCode' => 143, 'byLaunchroom' => true]);

    expect(Recovery::query()->count())->toBe(0);
});

test('an automatic rollback is a story; a manual one is not', function (): void {
    $world = DeploymentUi::make();
    $live = $world->latest($world->web);
    Deployment::query()->whereKey($live->id)->update(['trigger' => DeploymentTrigger::Rollback->value, 'rollback_reason' => "{$live->public_id} kept crashing after it went live, so launchroom rolled back.", 'queued_at' => now()->subSeconds(100), 'went_live_at' => now()->subSeconds(60)]);

    $stories = resolve(RecoveryStories::class)->for($world->team, now()->subDays(7));

    expect($stories)->toHaveCount(1)
        ->and($stories[0]->kind)->toBe(RecoveryStoryKind::RolledBack)
        ->and($stories[0]->title)->toBe('web’s new version failed after it went live')
        ->and($stories[0]->outcome)->toBe('Rolled back, the previous version was live again in 40 seconds.');

    Deployment::query()->whereKey($live->id)->update(['rollback_reason' => null]);

    expect(resolve(RecoveryStories::class)->for($world->team, now()->subDays(7)))->toBe([]);
    expect($live->refresh()->status)->toBe(DeploymentStatus::Active);
});

test('stories never cross teams', function (): void {
    $world = DeploymentUi::make();
    $other = DeploymentUi::make();
    $placement = livePlacement($world);

    recoveryEvent($world, $placement, 'health_failing', 1, 600);
    recoveryEvent($world, $placement, 'restarted', 2, 300, ['reason' => 'health']);
    recoveryEvent($world, $placement, 'health_passing', 3, 290);

    expect(resolve(RecoveryStories::class)->count($world->team, now()->subDays(7)))->toBe(1)
        ->and(resolve(RecoveryStories::class)->count($other->team, now()->subDays(7)))->toBe(0);
});
