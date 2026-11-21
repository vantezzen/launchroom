<?php

declare(strict_types=1);

namespace App\Support\Hibernation;

use App\Support\Protocol\Limits;

/**
 * The wake order of a hibernation group's members (docs/24 §4.1, §5):
 * databases wake first (stage 0); any other member wakes after the members
 * it connects to (1 + their highest stage, capped at 3). Members of a cycle
 * share a stage. Pure.
 */
final class WakeStages
{
    /**
     * @param  array<string, array{database: bool, needs: list<string>}>  $members  member id => whether it is a database and the member ids it connects to
     * @return array<string, int> member id => stage
     */
    public static function of(array $members): array
    {
        $components = self::components($members);
        $componentOf = [];

        foreach ($components as $index => $component) {
            foreach ($component as $id) {
                $componentOf[$id] = $index;
            }
        }

        // Tarjan yields components in reverse topological order: dependencies first.
        $stageOf = [];

        foreach ($components as $index => $component) {
            $database = array_all($component, static fn (string $id): bool => $members[$id]['database']);
            $highest = -1;

            foreach ($component as $id) {
                foreach ($members[$id]['needs'] as $need) {
                    if (isset($componentOf[$need]) && $componentOf[$need] !== $index) {
                        $highest = max($highest, $stageOf[$componentOf[$need]] ?? 0);
                    }
                }
            }

            $stageOf[$index] = $database && $highest < 0 ? 0 : min(Limits::HIBERNATION_MAX_STAGE, max(1, $highest + 1));
        }

        $stages = [];

        foreach (array_keys($members) as $id) {
            $stages[$id] = $stageOf[$componentOf[$id]];
        }

        return $stages;
    }

    /**
     * Strongly connected components (Tarjan), dependencies before dependents.
     *
     * @param  array<string, array{database: bool, needs: list<string>}>  $members
     * @return list<list<string>>
     */
    private static function components(array $members): array
    {
        $index = 0;
        $indices = [];
        $low = [];
        $stack = [];
        $onStack = [];
        $out = [];

        $visit = static function (string $id) use (&$visit, &$index, &$indices, &$low, &$stack, &$onStack, &$out, $members): void {
            $indices[$id] = $low[$id] = $index++;
            $stack[] = $id;
            $onStack[$id] = true;

            foreach ($members[$id]['needs'] as $need) {
                if (! isset($members[$need])) {
                    continue;
                }

                if (! isset($indices[$need])) {
                    $visit($need);
                    $low[$id] = min($low[$id], $low[$need]);
                } elseif (isset($onStack[$need])) {
                    $low[$id] = min($low[$id], $indices[$need]);
                }
            }

            if ($low[$id] === $indices[$id]) {
                $component = [];

                do {
                    $top = array_pop($stack);
                    unset($onStack[$top]);
                    $component[] = $top;
                } while ($top !== $id);

                $out[] = $component;
            }
        };

        foreach (array_keys($members) as $id) {
            if (! isset($indices[$id])) {
                $visit($id);
            }
        }

        return $out;
    }
}
