<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Storage\StorageSetupRefusal;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * What a server tried on network storage during its setup (TaskCompletion
 * `storageSetup.checks`, D170), kept in `storages.checks`. `warnings` would
 * have refused a share launchroom mounts itself.
 */
final class StorageChecks extends Data
{
    /**
     * @param  list<StorageSetupRefusal>|null  $warnings
     */
    public function __construct(
        /** Files keep extended attributes, which Buckets need. */
        public bool $xattr,
        /** File locks work, which databases use. */
        public bool $lock,
        #[Max(8)]
        public ?array $warnings = null,
    ) {}
}
