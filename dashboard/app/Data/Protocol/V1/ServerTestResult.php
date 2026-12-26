<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * TaskCompletion `serverTest` of a `server_test` task ("Test this server",
 * D168): what launchroomd measured; a part it couldn't measure is null
 * (`diskSkipped` says why the disk part is missing).
 */
final class ServerTestResult extends Data
{
    public function __construct(
        #[Regex(Report::TIME_PATTERN)]
        public string $startedAt,
        #[Min(0)]
        public int $durationMs,
        #[Max(16)]
        public string $arch,
        public ?ServerTestCpu $cpu = null,
        public ?ServerTestDisk $disk = null,
        #[In(['low_space', 'failed'])]
        public ?string $diskSkipped = null,
    ) {}
}
