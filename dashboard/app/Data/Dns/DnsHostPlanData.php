<?php

declare(strict_types=1);

namespace App\Data\Dns;

use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Data;

/**
 * The Set up DNS diff of one hostname (D156): the record changes, the other
 * records of the name that stay as they are, and why nothing changes when
 * launchroom refuses.
 */
final class DnsHostPlanData extends Data
{
    /**
     * @param  list<DnsRecordChangeData>  $changes
     * @param  list<string>  $untouched  other records of the name ("MX 10 mail.example.com"), never changed
     */
    public function __construct(
        public string $hostname,
        /** The domain it belongs to (`dom_…`); a www redirect names its own. */
        public string $domainId,
        public ?string $zone,
        public array $changes = [],
        public array $untouched = [],
        /** Why launchroom changes nothing for this name. */
        public ?string $refusal = null,
        /** A choice launchroom made, in one sentence (an A record instead of a CNAME). */
        public ?string $note = null,
        #[Hidden]
        public ?string $zoneId = null,
    ) {}

    public function changeCount(): int
    {
        return $this->refusal !== null ? 0 : count(array_filter($this->changes, static fn (DnsRecordChangeData $change): bool => $change->change->changes()));
    }
}
