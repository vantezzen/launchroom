<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * BuildSummary `schedulers[]` (protocol SchedulerFact, docs/24 §3.3): a
 * library that runs scheduled jobs inside the app's own process, and the
 * manifest that named it. Such jobs don't run while the app hibernates.
 */
final class SchedulerFact extends Data
{
    public function __construct(
        #[Max(129), Regex(Grammar::SCHEDULER_LIBRARY)]
        public string $library,
        #[Max(1024), Regex(Grammar::REL_PATH)]
        public ?string $source = null,
    ) {}
}
