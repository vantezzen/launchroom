<?php

declare(strict_types=1);

use App\Data\Canvas\NodeStatusData;
use App\Data\Hibernation\HibernationWakeData;
use App\Enums\Hibernation\HibernationOutcome;
use App\Enums\Hibernation\HibernationState;
use App\Enums\Hibernation\HibernationTrigger;
use App\Enums\NodeStatusReason;
use App\Enums\ServiceRemedy;
use App\Enums\StatusTone;
use App\Enums\TeamRole;
use App\Models\Service;
use App\Queries\EnvironmentLiveStatus;
use App\Support\Canvas\NodeStatus;
use Illuminate\Support\Facades\Date;
use Tests\Support\DeploymentUi;
use Tests\Support\Hibernation;
use Tests\Support\Projects;

/*
| docs/24 §10, §13.3: "Hibernating" (idle, wakes on the next request) and
| "Waking up" are not problems; a refused wake is ("Can't wake", Wake
| anyway); for a minute after a wake the status says when it woke.
*/

beforeEach(fn () => Projects::useTestKek());
afterEach(fn () => Date::setTestNow());

function hibernationStatus(DeploymentUi $world, ?Service $service = null): NodeStatusData
{
    $id = ($service ?? $world->web)->public_id;

    foreach (resolve(EnvironmentLiveStatus::class)->for($world->production)->services as $entry) {
        if ($entry->serviceId === $id) {
            return $entry->status;
        }
    }

    throw new RuntimeException("{$id} is not in the live status.");
}

function asleep(DeploymentUi $world): string
{
    $workload = Hibernation::placement(Hibernation::instance($world))->workload_id;
    Hibernation::report($world->server, phases: [$workload => 'hibernating']);

    return $workload;
}

test('a hibernating service says so since its group went to sleep, and is not a problem', function (): void {
    $world = Hibernation::world();
    asleep($world);
    $group = Hibernation::group($world->server, Hibernation::instance($world));

    $status = hibernationStatus($world);

    expect($status->reason)->toBe(NodeStatusReason::Hibernating)
        ->and($status->label)->toBe('Hibernating')
        ->and($status->state)->toBe(StatusTone::Idle)
        ->and($status->since?->getTimestamp())->toBe($group->since->getTimestamp())
        ->and($status->remedy)->toBeNull()
        ->and($status->reason->isNotServing())->toBeFalse();
});

test('without its group yet, the phase alone says Hibernating', function (): void {
    $world = Hibernation::world();
    asleep($world);

    expect(hibernationStatus($world)->reason)->toBe(NodeStatusReason::Hibernating);
});

test('a waking group says Waking up', function (): void {
    $world = Hibernation::world();
    $workload = Hibernation::placement(Hibernation::instance($world))->workload_id;
    Hibernation::report($world->server, phases: [$workload => 'starting']);
    Hibernation::group($world->server, Hibernation::instance($world), HibernationState::Waking, ['since' => now()->subSeconds(2)]);

    $status = hibernationStatus($world);

    expect($status->reason)->toBe(NodeStatusReason::Waking)
        ->and($status->label)->toBe('Waking up')
        ->and($status->state)->toBe(StatusTone::Progress);
});

test('a wake refused for memory is a warning with Wake anyway', function (): void {
    $world = Hibernation::world();
    asleep($world);
    Hibernation::group($world->server, Hibernation::instance($world), attributes: [
        'last_wake' => new HibernationWakeData(now()->subMinute()->toIso8601ZuluString(), HibernationTrigger::Request, HibernationOutcome::Refused),
    ]);

    $status = hibernationStatus($world);

    expect($status->reason)->toBe(NodeStatusReason::WakeRefused)
        ->and($status->label)->toBe('Can’t wake')
        ->and($status->state)->toBe(StatusTone::Warning)
        ->and($status->cause)->toBe('its server is short on memory')
        ->and($status->remedy)->toBe(ServiceRemedy::Wake)
        ->and(ServiceRemedy::Wake->label())->toBe('Wake anyway');
});

test('for a minute after a wake, Live says when it woke', function (): void {
    $world = Hibernation::world();
    $wokeAt = now()->subSeconds(3);
    Hibernation::group($world->server, Hibernation::instance($world), HibernationState::Awake, [
        'last_wake' => new HibernationWakeData($wokeAt->toIso8601ZuluString(), HibernationTrigger::Request, HibernationOutcome::Ready, 412),
    ]);

    $status = hibernationStatus($world);

    expect($status->reason)->toBe(NodeStatusReason::Live)
        ->and($status->cause)->toBe('woke')
        ->and($status->since?->getTimestamp())->toBe($wokeAt->getTimestamp());

    Date::setTestNow(now()->addSeconds(61));

    expect(hibernationStatus($world)->cause)->toBeNull();
});

test('environment summaries: hibernating counts, and doesn\'t make an environment partly running', function (array $reasons, NodeStatusReason $reason, string $label): void {
    $statuses = array_map(static fn (NodeStatusReason $r): NodeStatusData => new NodeStatusData($r->tone(), $r, $r->label()), $reasons);
    $aggregate = NodeStatus::aggregate($statuses);

    expect($aggregate->reason)->toBe($reason)->and($aggregate->label)->toBe($label);
})->with([
    'all' => [[NodeStatusReason::Hibernating, NodeStatusReason::Hibernating], NodeStatusReason::Hibernating, 'Hibernating'],
    'some' => [[NodeStatusReason::Hibernating, NodeStatusReason::Hibernating, NodeStatusReason::NotDeployed], NodeStatusReason::Hibernating, '2 services hibernating'],
    'live with others' => [[NodeStatusReason::Live, NodeStatusReason::Hibernating], NodeStatusReason::Live, 'Live'],
]);

test('the server page sums what hibernation frees and looks for a recommendation without lazy loading', function (): void {
    $world = Hibernation::world();
    $owner = $world->member(TeamRole::Owner);
    // A second web service that is awake: the recommendation looks at it (its health check, its deployment).
    $api = Projects::image($world->project, 'api');
    $world->deploy();
    expect(Hibernation::instance($world, $api)->active_deployment_id)->not->toBeNull();
    Hibernation::group($world->server, Hibernation::instance($world), HibernationState::Asleep, ['freed_mb' => 420]);

    $this->actingAs($owner)->get(route('servers.show', $world->server->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->loadDeferredProps('details', fn ($late) => $late->where('hibernation.freedMb', 420)->has('hibernation.services', 1)));
});
