<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * Where a start-to-ready sample came from (workload_start_samples.source, docs/24 §3.4).
 */
enum StartSampleSource: string
{
    case Deploy = 'deploy';
    case Restart = 'restart';
    case Wake = 'wake';
}
