<?php

declare(strict_types=1);

namespace App\Data\Backups;

use App\Data\Servers\DeviceData;
use App\Data\Storage\StorageChoiceData;
use Spatie\LaravelData\Data;

/** How big a restore is and where its data can go (D170), for the restore dialog. */
final class RestorePlanData extends Data
{
    /**
     * @param  list<StorageChoiceData>  $places  the built-in disk's id is `own`; none when there is nothing to choose
     */
    public function __construct(
        /** What it writes; null when nothing says. */
        public ?int $bytes,
        /** The backup's own size, when `bytes` is an estimate from it. */
        public ?int $estimatedFromBytes,
        /** The server it goes to, when only one can be. */
        public ?string $server,
        public ?DeviceData $device,
        public array $places,
        /** Preselected; null leaves the server and its built-in disk to the first deploy. */
        public ?string $suggested,
        /** Where a restore in place finds the data now; null when that place is gone, and for a new service. */
        public ?string $current,
        /** A new service may also go on any server's built-in disk. */
        public bool $anyServer,
        /** The storage the data was on, when it isn't there any more. */
        public ?string $lost,
        /** Why the restore can't start where the data is, without a choice of places. */
        public ?string $refusal,
        /** @var list<string> */
        public array $warnings,
        public bool $needsConfirmation,
        public bool $canAddStorage,
    ) {}
}
