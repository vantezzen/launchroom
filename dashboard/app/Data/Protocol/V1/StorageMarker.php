<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Support\Protocol\Limits;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * The marker `launchroom/.storage` on a storage (D170). It identifies the
 * storage, it is not a lock. Its ids come from the disk: compare them with
 * this team's records before acting on them.
 */
final class StorageMarker extends Data
{
    /**
     * @param  list<StorageMarkerVolume>|null  $volumes
     */
    public function __construct(
        #[Min(1)]
        public int $version,
        #[PublicIdOf('sto')]
        public string $storage,
        #[PublicIdOf('ins')]
        public string $installation,
        #[Max(Limits::STORAGE_FOLDERS)]
        public ?array $volumes = null,
        /** The one server a disk belongs to; null on shared storage and in older markers. */
        #[PublicIdOf('srv')]
        public ?string $server = null,
    ) {}
}
