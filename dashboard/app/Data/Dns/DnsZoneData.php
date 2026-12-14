<?php

declare(strict_types=1);

namespace App\Data\Dns;

use Spatie\LaravelData\Data;

/**
 * A zone a DNS connection's token can edit (D156): the provider's id and the
 * zone's name. Secret-free; stored in `dns_connections.zones`.
 */
final class DnsZoneData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        /** The provider serves the zone (Cloudflare `active`); records of other zones change nothing. */
        public bool $active = true,
    ) {}
}
