<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Support\Variables\CommonVariables;
use Spatie\LaravelData\Data;

/**
 * The settings a service's code reads that aren't set, grouped for Build's
 * one summary card (docs/04 §4, U20): common ones most apps set, then the
 * rest without a fallback in code, then the rest with one. Secrets the app
 * can't run without are {@see DetectedPlanData::$missingSecrets}, not here.
 * Names only, never values.
 */
final class UnsetVariablesData extends Data
{
    /**
     * @param  list<CommonVariableData>  $common
     * @param  list<string>  $withoutDefault  not common, no fallback in code
     * @param  list<string>  $withDefault  not common, a fallback wherever the code reads it
     */
    public function __construct(
        /** Every unset setting the code reads (all groups). */
        public int $total = 0,
        /** How many of them have a fallback in code. */
        public int $defaults = 0,
        /** False for plans from servers that don't report fallbacks yet: nothing counts as having one. */
        public bool $defaultsKnown = true,
        public array $common = [],
        public array $withoutDefault = [],
        public array $withDefault = [],
    ) {}

    /**
     * @param  list<string>  $unset  referenced and not set, sorted
     * @param  list<string>|null  $defaults  references with a fallback (null: unknown)
     */
    public static function group(array $unset, ?array $defaults): self
    {
        $hasDefault = static fn (string $key): bool => $defaults !== null && in_array($key, $defaults, true);
        $common = CommonVariables::among($unset);
        $rest = array_values(array_diff($unset, $common));

        return new self(
            total: count($unset),
            defaults: count(array_filter($unset, $hasDefault)),
            defaultsKnown: $defaults !== null,
            common: array_map(static fn (string $key): CommonVariableData => new CommonVariableData($key, CommonVariables::suggestion($key), $hasDefault($key)), $common),
            withoutDefault: array_values(array_filter($rest, static fn (string $key): bool => ! $hasDefault($key))),
            withDefault: array_values(array_filter($rest, $hasDefault)),
        );
    }
}
