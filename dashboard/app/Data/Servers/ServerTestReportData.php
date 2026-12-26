<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\HealthCheckState;
use Spatie\LaravelData\Data;

/**
 * The last finished server test, compared with the documented reference
 * (App\Support\Servers\ServerTestReference, docs/15 §2.7): a headline, then
 * CPU and disk lines. `diskSkipped` explains a missing disk part.
 */
final class ServerTestReportData extends Data
{
    /**
     * @param  list<ServerTestLineData>  $cpu
     * @param  list<ServerTestLineData>  $disk
     */
    public function __construct(
        public string $testedAt,
        public int $durationSeconds,
        public HealthCheckState $state,
        public string $headline,
        public array $cpu,
        public array $disk,
        public ?string $diskSkipped = null,
    ) {}
}
