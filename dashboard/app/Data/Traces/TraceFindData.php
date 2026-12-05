<?php

declare(strict_types=1);

namespace App\Data\Traces;

use App\Data\Security\SecurityServiceRefData;
use Spatie\LaravelData\Data;

/**
 * "Find a recent request" on the trace page (docs/23 §6): launchroom keeps
 * no log of single requests, so for an address and a time it says which
 * of the team's services answers there, opens its logs around then, lists
 * what the firewall recorded for that path, and gives the command that
 * fetches a fresh ray.
 */
final class TraceFindData extends Data
{
    /**
     * @param  list<TraceFindEventData>  $firewall  newest first, at most FindRecentRequest::EVENTS
     */
    public function __construct(
        /** The address as understood: host and path, without query string. */
        public string $address,
        public string $host,
        public string $path,
        /** Null when none of the team's services (that the member can see) answers at the host. */
        public ?SecurityServiceRefData $service,
        /** ISO 8601 UTC: the window searched. */
        public string $from,
        public string $to,
        /** Whether the member gave a time (otherwise the last hour). */
        public bool $around,
        /** The service's logs in the window. */
        public ?string $logsHref,
        public array $firewall,
        /** `curl -sI '<https URL>'`: its output carries a fresh ray to paste. */
        public string $command,
    ) {}
}
