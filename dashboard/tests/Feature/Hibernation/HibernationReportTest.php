<?php

declare(strict_types=1);

use App\Data\Activity\ActivityEntryData;
use App\Data\Activity\ActivityFiltersData;
use App\Enums\Hibernation\HibernationHold;
use App\Enums\Hibernation\HibernationOutcome;
use App\Enums\Hibernation\HibernationState;
use App\Enums\Hibernation\HibernationTrigger;
use App\Enums\Hibernation\StartSampleSource;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Models\Hibernation\HibernationEvent;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Hibernation\WorkloadStartSample;
use App\Models\LogChunk;
use App\Models\Team;
use App\Queries\TeamActivity;
use Illuminate\Support\Facades\Event;
use Tests\Support\Hibernation;
use Tests\Support\Projects;

/*
| docs/24 §12: Report.hibernation replaces the server's groups;
| Report.hibernationEvents are stored once, written to the members' logs,
| and wakes and starts become start-to-ready samples.
*/

beforeEach(fn () => Projects::useTestKek());

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function groupStatus(string $key, string $state = 'asleep', array $extra = []): array
{
    return ['key' => $key, 'state' => $state, 'since' => Hibernation::time(now()->subMinutes(5)->toImmutable()), ...$extra];
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function groupEvent(int $seq, string $key, string $kind, string $trigger, array $extra = []): array
{
    return ['seq' => $seq, 'group' => $key, 'at' => Hibernation::time(now()->toImmutable()), 'kind' => $kind, 'trigger' => $trigger, ...$extra];
}

test('the snapshot replaces the server\'s groups', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    $other = Team::factory()->create();

    Hibernation::report($world->server, [
        groupStatus($instance->public_id, 'asleep', ['freedMb' => 180, 'lastWake' => ['at' => Hibernation::time(now()->subHour()->toImmutable()), 'trigger' => 'request', 'outcome' => 'ready', 'readyMs' => 412]]),
        // Another team's key never resolves.
        groupStatus('sin_0'.str_repeat('Z', 25)),
    ]);

    $group = HibernationGroup::query()->sole();
    expect($group->key)->toBe($instance->public_id)
        ->and($group->service_instance_id)->toBe($instance->id)
        ->and($group->environment_id)->toBe($world->production->id)
        ->and($group->state)->toBe(HibernationState::Asleep)
        ->and($group->freed_mb)->toBe(180)
        ->and($group->last_wake?->outcome)->toBe(HibernationOutcome::Ready)
        ->and($group->last_wake?->readyMs)->toBe(412)
        ->and($other->id)->not->toBe($world->team->id);

    Hibernation::report($world->server, [groupStatus($instance->public_id, 'awake', ['hold' => 'task', 'hibernatesAt' => Hibernation::time(now()->addMinutes(30)->toImmutable())])]);
    $group = HibernationGroup::query()->sole();
    expect($group->state)->toBe(HibernationState::Awake)
        ->and($group->hold)->toBe(HibernationHold::Task)
        ->and($group->freed_mb)->toBe(0)
        ->and($group->last_wake)->toBeNull();

    // Omitted: no groups anymore.
    Hibernation::report($world->server);
    expect(HibernationGroup::query()->count())->toBe(0);
});

test('a stale report leaves the snapshot alone', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    Hibernation::report($world->server, [groupStatus($instance->public_id)]);

    Hibernation::report($world->server, [], seq: 1);

    expect(HibernationGroup::query()->count())->toBe(1);
});

test('a state change nudges the members\' status; an unchanged one doesn\'t', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    Event::fake([ServiceStatusChanged::class]);

    Hibernation::report($world->server, [groupStatus($instance->public_id)]);
    Event::assertDispatched(ServiceStatusChanged::class, static fn (ServiceStatusChanged $event): bool => $event->serviceIds === [$world->web->public_id]);

    Event::fake([ServiceStatusChanged::class]);
    Hibernation::report($world->server, [groupStatus($instance->public_id)]);
    Event::assertNotDispatched(ServiceStatusChanged::class);
});

test('events are stored once, written to the logs, and a wake is a start sample', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    $key = $instance->public_id;
    $events = [
        groupEvent(10, $key, 'hibernated', 'idle', ['durationMs' => 800, 'freedMb' => 183]),
        groupEvent(11, $key, 'woke', 'request', ['durationMs' => 412]),
        groupEvent(12, $key, 'wake_refused', 'request', ['needMb' => 420, 'availableMb' => 180]),
    ];

    Hibernation::report($world->server, hibernationEvents: $events);
    Hibernation::report($world->server, hibernationEvents: $events);

    expect(HibernationEvent::query()->count())->toBe(3)
        ->and(HibernationEvent::query()->where('seq', 11)->sole()->trigger)->toBe(HibernationTrigger::Request);

    $texts = LogChunk::query()->where('source_id', Hibernation::placement($instance)->deployment->public_id)->get()
        ->flatMap(static fn (LogChunk $chunk): array => array_column($chunk->lines, 'text'))->all();

    expect($texts)->toContain('Hibernated after 30 minutes without requests. Freed about 180 MB.')
        ->and($texts)->toContain('Woke on a request. Ready in 0.4 s.')
        ->and($texts)->toContain('Couldn’t wake: needs about 420 MB, 180 MB available.');

    $sample = WorkloadStartSample::query()->sole();
    expect($sample->source)->toBe(StartSampleSource::Wake)
        ->and($sample->ready_ms)->toBe(412)
        ->and($sample->service_instance_id)->toBe($instance->id);
});

test('a refused wake shows in the team activity', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    Hibernation::report($world->server, hibernationEvents: [groupEvent(5, $instance->public_id, 'wake_refused', 'request', ['needMb' => 420, 'availableMb' => 180])]);

    $entry = collect(resolve(TeamActivity::class)->get($world->team->id, new ActivityFiltersData))
        ->first(static fn (ActivityEntryData $entry): bool => str_starts_with($entry->id, 'hib_'));

    expect($entry?->title)->toBe('web couldn’t wake: its server is short on memory')
        ->and($entry?->detail)->toBe('Needs about 420 MB, 180 MB available.')
        ->and($entry?->status)->toBe('failed');
});

test('a container start to its first passing check is a sample; 20 are kept', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    $workload = Hibernation::placement($instance)->workload_id;
    $started = now()->subSeconds(10)->toImmutable();

    Hibernation::report($world->server, events: [
        ['seq' => 100, 'workload' => $workload, 'at' => Hibernation::time($started), 'kind' => 'started'],
        ['seq' => 101, 'workload' => $workload, 'at' => Hibernation::time($started->addMilliseconds(1500)), 'kind' => 'health_passing'],
    ]);

    $sample = WorkloadStartSample::query()->sole();
    expect($sample->ready_ms)->toBe(1500)
        // The active deployment's container started again: a restart.
        ->and($sample->source)->toBe(StartSampleSource::Restart);

    foreach (range(1, 25) as $i) {
        WorkloadStartSample::query()->create(['service_instance_id' => $instance->id, 'workload_id' => $workload, 'started_at' => now()->subDays(2)->addMinutes($i), 'ready_ms' => 100, 'source' => StartSampleSource::Deploy]);
    }

    Hibernation::report($world->server, hibernationEvents: [groupEvent(20, $instance->public_id, 'woke', 'request', ['durationMs' => 300])]);

    expect(WorkloadStartSample::query()->where('service_instance_id', $instance->id)->count())->toBe(WorkloadStartSample::KEEP)
        ->and(WorkloadStartSample::query()->where('ready_ms', 1500)->exists())->toBeTrue();
});
