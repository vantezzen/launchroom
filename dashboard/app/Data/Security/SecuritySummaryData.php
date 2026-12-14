<?php

declare(strict_types=1);

namespace App\Data\Security;

use Spatie\LaravelData\Data;

/**
 * The summary tiles (docs/22 §9.2): the protections at work in numbers.
 */
final class SecuritySummaryData extends Data
{
    /**
     * @param  list<int>  $blockedSeries  per bucket of the range
     */
    public function __construct(
        /** Things to fix: open "Action needed" packages (FixGroups). */
        public int $actionNeeded,
        public int $actionNeededServices,
        public int $packages,
        public int $servicesChecked,
        public int $pendingInventories,
        public int $blocked,
        public ?int $previousBlocked,
        public array $blockedSeries,
        public int $protectedServices,
        public int $watchingServices,
        public int $routedServices,
        /** Requests served in the range (for the blocked share); null without traffic. */
        public ?int $requests = null,
        /** Requests the domains' rate limits answered with 429 in the range (D147). */
        public int $rateLimited = 0,
        /** Requests rate limits in Log only would have answered with 429 in the range (D147). */
        public int $rateDetected = 0,
        /** What the domains' bot protection did in the range (D158). */
        public BotCheckCountsData $botCheck = new BotCheckCountsData,
    ) {}
}
