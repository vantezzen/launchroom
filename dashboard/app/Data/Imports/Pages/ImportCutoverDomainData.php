<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Data\Canvas\DnsRecordData;
use App\Data\Domains\DnsCheckData;
use App\Enums\Dns\DnsSetupOffer;
use App\Enums\Imports\CutoverState;
use Spatie\LaravelData\Data;

/**
 * One domain on the cutover page (docs/25 §6.5): who serves it, the
 * launchroom address to check first, the records to set and the latest check.
 */
final class ImportCutoverDomainData extends Data
{
    /**
     * @param  list<DnsRecordData>  $records
     * @param  list<string>  $sourceRecords
     */
    public function __construct(
        /** The domain item (`iri_…`): Check now posts to it. */
        public string $itemId,
        public string $hostname,
        public string $project,
        public string $service,
        public ?string $serviceHref,
        /** The service's launchroom address ("Open launchroom address"). */
        public ?string $launchroomUrl,
        public CutoverState $state,
        /** The old platform hosts this domain's DNS: change the records there. */
        public bool $dnsAtSource,
        public array $records,
        public ?DnsCheckData $check,
        /** The records the source's DNS has for it now ("TYPE name value"), when it hosts the zone. */
        public array $sourceRecords = [],
        /** The launchroom domain (`dom_…`), for Set up DNS. */
        public ?string $domainId = null,
        /** Set up DNS through the team's DNS connection (D156); null: not offered. */
        public ?DnsSetupOffer $dnsSetup = null,
    ) {}
}
