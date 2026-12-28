<?php

declare(strict_types=1);

namespace App\Data\Alerts;

use Spatie\LaravelData\Data;

/**
 * Who tells the owner when the dashboard, or the server it runs on, is down
 * (D90, D181). Instance owners in the team of the dashboard's server only.
 */
final class OutageCoverageData extends Data
{
    public function __construct(
        /** The dashboard's server. */
        public string $serverName,
        /** Another server that watches it from outside; null: only an outside monitor can report that server's outage. */
        public ?string $outsideServerName,
        /** An email channel can be sent by the servers themselves. */
        public bool $fallbackEmailAvailable,
        /** `/up/ready`, the address for an outside monitor. */
        public string $monitorUrl,
        /** Whether a monitor on the internet can reach the dashboard. */
        public bool $publicAddress,
    ) {}
}
