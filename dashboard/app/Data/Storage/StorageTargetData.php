<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** A place as a choice in a dialog: whether everything of the plan can go there (D170). */
final class StorageTargetData extends Data
{
    /**
     * @param  list<string>  $warnings  sentences
     */
    public function __construct(
        public StoragePlaceData $place,
        public bool $suggested,
        /** Suggested for a measured reason: faster, more room, or the data was there before. */
        public bool $recommended,
        /** Everything is there already. */
        public bool $current,
        /** Why it can't be picked, as a sentence. */
        public ?string $refusal,
        public array $warnings,
        public bool $needsConfirmation,
    ) {}
}
