<?php

declare(strict_types=1);

namespace App\Data\Servers;

use Spatie\LaravelData\Data;

/**
 * The server page's "Test this server" (D168): whether a test can start
 * (`unavailable` says why not, for people who may run one), the one-time
 * offer after a server connected, the newest task and the last report.
 */
final class ServerTestData extends Data
{
    public function __construct(
        public bool $canRun,
        public ?string $unavailable,
        public bool $offer,
        public ?ServerTestTaskData $task,
        public ?ServerTestReportData $report,
    ) {}
}
