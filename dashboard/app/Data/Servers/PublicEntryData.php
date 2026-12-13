<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\Servers\PublicEntryStatus;
use Spatie\LaravelData\Data;

/**
 * Whether a team's traffic can reach it (D151, docs/05 §4.4, docs/08 §14),
 * from App\Queries\PublicEntryOverview: shown on the server page, on
 * domains and in Add server's "Public server in front".
 */
final class PublicEntryData extends Data
{
    /**
     * @param  list<PublicEntryServerData>  $hidden  edges behind NAT the internet can't reach
     */
    public function __construct(
        /** Every edge of the team is hidden from the internet: nothing serves the domains. */
        public bool $needed,
        public array $hidden,
        /** The newest server added as a public entry, until a week after it took the traffic. */
        public ?PublicEntryServerData $entry,
        public ?PublicEntryStatus $entryStatus,
        /** Why the entry's check fails ("nothing answered on port 80 in time"). */
        public ?string $entryError,
        /** A server of the team with a public address that could serve traffic instead (turn on Serve traffic). */
        public ?PublicEntryServerData $candidate,
        /** The control-plane server stays an edge for the dashboard after a move. */
        public ?string $keepsDashboard,
        /** Add server with "Public server in front" chosen; null without permission. */
        public ?string $addUrl,
    ) {}

    public function shows(): bool
    {
        return $this->needed || ($this->entry instanceof PublicEntryServerData && $this->entryStatus !== PublicEntryStatus::Moved);
    }
}
