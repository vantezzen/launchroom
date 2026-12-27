<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Servers\RetiredVolumeData;
use App\Data\Servers\ServerDiskData;
use Spatie\LaravelData\Data;

/** Props of `pages/storage/built-in`: a server's built-in disk (D170). */
final class BuiltInDiskPageData extends Data
{
    /**
     * @param  list<StorageMoveData>  $moves
     * @param  list<RetiredVolumeData>  $retired
     */
    public function __construct(
        public string $teamId,
        public StorageHostData $host,
        /** "Frankfurt", when known. */
        public ?string $place,
        /** Images, the build cache and the cleanup; it lists no other storage of the server. */
        public ServerDiskData $disk,
        public array $moves,
        public StorageCanData $can,
        /** Data of deleted services that is still on it. */
        public array $retired,
        /** Where that data is deleted or kept. */
        public string $retiredHref,
        public bool $canTest,
        public bool $testing,
        /** The last test failed. */
        public bool $testFailed,
    ) {}
}
