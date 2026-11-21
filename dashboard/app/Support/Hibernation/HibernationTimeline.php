<?php

declare(strict_types=1);

namespace App\Support\Hibernation;

use Carbon\CarbonImmutable;

/**
 * The last hours of a hibernation group as awake and asleep spans (docs/24
 * §13.4), from its `hibernated` and `woke` events. Pure.
 */
final class HibernationTimeline
{
    /**
     * @param  list<array{at: CarbonImmutable, kind: string, durationMs: int|null}>  $events  oldest first, including the last one before $from
     * @return list<array{from: string, to: string, asleep: bool}>
     */
    public static function spans(array $events, CarbonImmutable $from, CarbonImmutable $to, bool $asleepNow): array
    {
        $asleep = null;
        $start = $from;
        $spans = [];

        foreach ($events as $event) {
            $kind = $event['kind'];

            if ($kind !== 'hibernated' && $kind !== 'woke') {
                continue;
            }

            // A wake's span starts when the wake started.
            $at = $kind === 'woke' && $event['durationMs'] !== null ? $event['at']->subMilliseconds($event['durationMs']) : $event['at'];
            $nowAsleep = $kind === 'hibernated';

            if ($at->lessThanOrEqualTo($from)) {
                $asleep = $nowAsleep;

                continue;
            }

            if ($at->greaterThan($to)) {
                break;
            }

            $asleep ??= ! $nowAsleep;

            if ($asleep !== $nowAsleep) {
                $spans[] = ['from' => $start->toIso8601ZuluString(), 'to' => $at->toIso8601ZuluString(), 'asleep' => $asleep];
                $start = $at;
                $asleep = $nowAsleep;
            }
        }

        $spans[] = ['from' => $start->toIso8601ZuluString(), 'to' => $to->toIso8601ZuluString(), 'asleep' => $asleep ?? $asleepNow];

        return array_values(array_filter($spans, static fn (array $span): bool => $span['from'] !== $span['to']));
    }
}
