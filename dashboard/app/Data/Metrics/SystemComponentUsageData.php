<?php

declare(strict_types=1);

namespace App\Data\Metrics;

use App\Enums\SystemComponent;
use Spatie\LaravelData\Data;

/** What one part of launchroom uses on a server now (D169). */
final class SystemComponentUsageData extends Data
{
    public function __construct(
        public SystemComponent $component,
        public string $label,
        public string $detail,
        public ?float $cpuCores,
        public ?int $memMb,
    ) {}

    /**
     * From `server_metric_samples.components` (written by MetricSamples).
     *
     * @return list<self>|null null when the server doesn't report them
     */
    public static function fromStored(mixed $json): ?array
    {
        $items = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($items)) {
            return null;
        }

        $out = [];

        foreach ($items as $item) {
            $component = is_array($item) && is_string($item['c'] ?? null) ? SystemComponent::tryFrom($item['c']) : null;

            if (! $component instanceof SystemComponent) {
                continue;
            }

            $cpu = $item['cpu'] ?? null;
            $mem = $item['mem'] ?? null;
            $out[] = new self($component, $component->label(), $component->detail(), is_numeric($cpu) ? (float) $cpu : null, is_int($mem) ? $mem : null);
        }

        return $out;
    }
}
