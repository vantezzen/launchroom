<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StoragePlanWarning;
use App\Enums\Storage\StorageSizeSource;
use Spatie\LaravelData\Data;

/** One item of a {@see StoragePlanData}. */
final class StoragePlanItemData extends Data
{
    /**
     * @param  list<StoragePlanWarning>  $warnings
     */
    public function __construct(
        public string $key,
        public string $name,
        /** The place launchroom would pick; null when none takes it. */
        public ?string $suggested,
        public ?string $chosen,
        public ?int $bytes,
        public StorageSizeSource $source,
        public bool $estimate,
        /** Room it takes, without the reserve. */
        public int $neededBytes,
        public array $warnings = [],
        public ?StoragePlanRefusal $refusal = null,
        public ?string $refusalText = null,
    ) {}
}
