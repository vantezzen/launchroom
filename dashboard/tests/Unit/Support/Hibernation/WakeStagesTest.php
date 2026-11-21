<?php

declare(strict_types=1);

use App\Support\Hibernation\FreedMemory;
use App\Support\Hibernation\HibernationTimeline;
use App\Support\Hibernation\WakeDuration;
use App\Support\Hibernation\WakeStages;
use Carbon\CarbonImmutable;

/*
| docs/24 §4.1, §8.3, §12, §13.4: wake stages, memory and time words, the
| 24-hour strip.
*/

/**
 * @param  list<string>  $needs
 * @return array{database: bool, needs: list<string>}
 */
function member(array $needs = [], bool $database = false): array
{
    return ['database' => $database, 'needs' => $needs];
}

test('databases wake first, then whatever needs them, in order', function (): void {
    expect(WakeStages::of([
        'db' => member(database: true),
        'cache' => member(database: true),
        'api' => member(['db', 'cache']),
        'web' => member(['api']),
        'worker' => member(['web', 'db']),
        'lonely' => member(),
    ]))->toBe(['db' => 0, 'cache' => 0, 'api' => 1, 'web' => 2, 'worker' => 3, 'lonely' => 1]);
});

test('stages stop at 3', function (): void {
    expect(WakeStages::of([
        'a' => member(database: true), 'b' => member(['a']), 'c' => member(['b']), 'd' => member(['c']), 'e' => member(['d']),
    ]))->toBe(['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3, 'e' => 3]);
});

test('members of a cycle share a stage; unknown needs are ignored', function (): void {
    expect(WakeStages::of([
        'db' => member(database: true),
        'web' => member(['api', 'db']),
        'api' => member(['web', 'outside']),
        'admin' => member(['web']),
    ]))->toBe(['db' => 0, 'web' => 1, 'api' => 1, 'admin' => 2]);
});

test('a group of databases only wakes at stage 0', function (): void {
    expect(WakeStages::of(['pg' => member(database: true), 'redis' => member(database: true)]))->toBe(['pg' => 0, 'redis' => 0]);
});

test('memory and times in words', function (): void {
    expect(FreedMemory::text(183))->toBe('about 180 MB')
        ->and(FreedMemory::text(4))->toBe('about 10 MB')
        ->and(FreedMemory::text(1230))->toBe('about 1.2 GB')
        ->and(FreedMemory::amount(2048))->toBe('2 GB')
        ->and(WakeDuration::text(412))->toBe('0.4 s')
        ->and(WakeDuration::text(12_300))->toBe('12 s')
        ->and(WakeDuration::text(150_000))->toBe('3 min')
        ->and(WakeDuration::idle(30))->toBe('30 minutes')
        ->and(WakeDuration::idle(60))->toBe('1 hour')
        ->and(WakeDuration::idle(1440))->toBe('24 hours');
});

test('the strip spans awake and asleep from the events', function (): void {
    $to = CarbonImmutable::parse('2026-11-21T12:00:00Z');
    $from = $to->subDay();
    $spans = HibernationTimeline::spans([
        ['at' => $from->subHour(), 'kind' => 'hibernated', 'durationMs' => null],
        ['at' => $from->addHours(2), 'kind' => 'woke', 'durationMs' => 1000],
        ['at' => $from->addHours(5), 'kind' => 'hibernated', 'durationMs' => 300],
    ], $from, $to, asleepNow: true);

    expect($spans)->toBe([
        ['from' => '2026-11-20T12:00:00Z', 'to' => '2026-11-20T13:59:59Z', 'asleep' => true],
        ['from' => '2026-11-20T13:59:59Z', 'to' => '2026-11-20T17:00:00Z', 'asleep' => false],
        ['from' => '2026-11-20T17:00:00Z', 'to' => '2026-11-21T12:00:00Z', 'asleep' => true],
    ])->and(HibernationTimeline::spans([], $from, $to, asleepNow: false))->toBe([
        ['from' => '2026-11-20T12:00:00Z', 'to' => '2026-11-21T12:00:00Z', 'asleep' => false],
    ]);
});
