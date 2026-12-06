<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * TaskCompletion `cronRequest` of a `cron_request` task (Run now of a
 * request-path cron, D139): when the request started and how it went
 * ({@see CronRequestOutcome}'s fields), `timedOut` when it got no answer
 * within the cron's timeout.
 */
final class CronRequestResult extends Data
{
    public function __construct(
        #[Regex(Report::TIME_PATTERN)]
        public string $startedAt,
        #[Min(0)]
        public int $durationMs = 0,
        #[Min(100), Max(599)]
        public int|Optional $status = new Optional,
        #[Max(1024)]
        public string|Optional $body = new Optional,
        #[Max(256)]
        public string|Optional $error = new Optional,
        public bool|Optional $timedOut = new Optional,
    ) {}

    public function outcome(): CronRequestOutcome
    {
        return new CronRequestOutcome($this->durationMs, $this->status, $this->body, $this->error);
    }
}
