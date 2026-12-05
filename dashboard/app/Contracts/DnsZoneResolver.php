<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Network\DnsZone;

/**
 * Finds the DNS zone a hostname lives in and its nameservers, from public
 * recursive resolvers (docs/05 §5): the zone gives the record's relative
 * name ("www" in example.co.uk), the nameservers the DNS provider whose
 * steps the domains section shows. Display only, never routing.
 */
interface DnsZoneResolver
{
    public function zone(string $hostname): ?DnsZone;
}
