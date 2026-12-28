<?php

declare(strict_types=1);

namespace App\Data\Metrics;

use Spatie\LaravelData\Data;

/**
 * Open connections of a managed database (D180), aligned with the
 * response's `timestamps`: the most in each bucket.
 */
final class ConnectionUsageData extends Data
{
    /**
     * @param  list<float|null>  $used
     */
    public function __construct(
        public array $used,
        /** The most in the range. */
        public ?int $peak,
        /** Newest minute (≤ 5 minutes old). */
        public ?int $current,
        /** How many the database allows. */
        public ?int $limit,
        /** The server that has to be updated before it reports them. */
        public ?string $updateServer,
    ) {}
}
