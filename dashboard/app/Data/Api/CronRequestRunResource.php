<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Data\Services\CronRunData;
use Spatie\LaravelData\Data;

/**
 * Run now of a cron that requests a path (D139): the task that carries it
 * and the run as the cron's history shows it (status code, duration, the
 * start of a failed answer, masked).
 */
final class CronRequestRunResource extends Data
{
    public function __construct(
        /** `tsk_…`: follow it with GET …/cron-request-runs/{task}. */
        public string $task,
        /** Null until the run is recorded. */
        public ?CronRunData $run,
    ) {}
}
