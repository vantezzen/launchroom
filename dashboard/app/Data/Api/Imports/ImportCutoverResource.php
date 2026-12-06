<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Data\Imports\Pages\ImportCopyLatestData;
use App\Data\Imports\Pages\ImportCutoverDomainData;
use App\Data\Imports\Pages\ImportCutoverHintData;
use Spatie\LaravelData\Data;

/**
 * The switch (docs/25 §6.5): who serves each imported domain now and the
 * records to point it at launchroom, and the databases whose latest data
 * can be copied once the app at the source is stopped.
 */
final class ImportCutoverResource extends Data
{
    /**
     * @param  list<ImportCutoverDomainData>  $domains
     * @param  list<ImportCopyLatestData>  $databases
     * @param  list<ImportCutoverHintData>  $hints  what to do at the source before the last copy
     */
    public function __construct(
        /** `irn_…` */
        public string $run,
        public array $domains,
        public array $databases,
        /** A domain still points at the old platform: lower its TTL first. */
        public bool $lowerTtlHint,
        public array $hints,
    ) {}
}
