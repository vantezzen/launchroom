<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A hostname that moves to launchroom when the user switches its DNS
 * (docs/25 §6.3). It is added with the project and serves nothing until
 * its records point here.
 */
final class PlannedDomainItem extends Data
{
    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $sourceRecords
     */
    public function __construct(
        public string $key,
        public string $project,
        public string $service,
        public string $hostname,
        public string $source,
        public bool $dnsAtSource = false,
        public ?string $redirectTo = null,
        /** Response headers it keeps from the source (D127), name => value. */
        public array $headers = [],
        /** The source's DNS records for it ("TYPE name value") when the source hosts the zone. */
        public array $sourceRecords = [],
    ) {}
}
