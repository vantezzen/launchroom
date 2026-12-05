<?php

declare(strict_types=1);

namespace App\Data\Analytics;

use Spatie\LaravelData\Data;

/**
 * One project of the team analytics overview (docs/15 §5.4): requests of
 * all its environments over the range and per bucket, the previous
 * period's requests, error shares, and its production environment for
 * the drill-down link.
 */
final class AnalyticsProjectData extends Data
{
    /**
     * @param  list<int>  $requestsSeries
     * @param  list<int>  $serverErrorSeries  5xx responses per bucket
     * @param  list<int>  $clientErrorSeries  4xx responses per bucket, without blocked requests
     */
    public function __construct(
        public string $id,
        public string $name,
        /** Slot 0–7 of the data palette (colour follows the project). */
        public int $colorSlot,
        public ?string $environmentId,
        public int $requests,
        public ?int $previousRequests,
        /** 5xx share in percent; null under RequestMetrics::MIN_REQUESTS. */
        public ?float $errorRatePct,
        /** 4xx share in percent (the app's own, without blocked requests); null under the minimum. */
        public ?float $clientErrorPct,
        public array $requestsSeries,
        /** Requests the web firewall refused. */
        public int $blocked = 0,
        public array $serverErrorSeries = [],
        public array $clientErrorSeries = [],
        /** The project's icon (Project::iconUrl), null for the monogram. */
        public ?string $iconUrl = null,
    ) {}
}
