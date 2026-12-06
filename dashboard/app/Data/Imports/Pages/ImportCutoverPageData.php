<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * Props of `imports/cutover` (docs/25 §6.5): every imported domain with its
 * state, and the databases whose copy can run again before the switch.
 */
final class ImportCutoverPageData extends Data
{
    /**
     * @param  list<ImportCutoverDomainData>  $domains
     * @param  list<ImportCopyLatestData>  $databases
     * @param  list<ImportCutoverHintData>  $hints  what to do at the source before Copy latest data
     */
    public function __construct(
        public ImportRunHeaderData $run,
        public array $domains,
        public array $databases,
        /** The TTL hint shows when a checked record's TTL is above an hour. */
        public bool $lowerTtlHint,
        public array $hints = [],
    ) {}
}
