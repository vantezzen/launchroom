<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Storage\StorageSetupAction;
use App\Enums\Storage\StorageSetupRefusal;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * TaskCompletion `storageSetup` of a `storage_setup` task (D170), also with
 * a failed task that carries a refusal.
 */
final class StorageSetupResult extends Data
{
    public function __construct(
        public StorageSetupAction $action,
        #[Min(0)]
        public int $durationMs,
        #[Min(0)]
        public ?int $totalMb = null,
        #[Min(0)]
        public ?int $freeMb = null,
        /** The marker now on the storage; with a marker refusal the one that was found. */
        public ?StorageMarker $marker = null,
        public ?StorageSetupRefusal $refusal = null,
        /** Where a network storage was found, also with the refusal `public`. */
        #[Max(45)]
        public ?string $address = null,
        public ?StorageChecks $checks = null,
    ) {}
}
