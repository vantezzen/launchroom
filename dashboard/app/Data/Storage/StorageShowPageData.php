<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Moves\HandoverData;
use App\Data\Servers\RetiredVolumeData;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** Props of `pages/storage/show` (D170). */
final class StorageShowPageData extends Data
{
    /**
     * @param  list<StorageCopyData>  $copies
     * @param  list<StorageUnknownFolderData>  $unknownFolders
     * @param  list<StorageMoveData>  $moves
     * @param  list<StorageConnectableData>  $connectable
     * @param  list<TakeoverData>  $takeovers
     * @param  list<RetiredVolumeData>  $retired
     */
    public function __construct(
        public string $teamId,
        public StorageData $storage,
        public array $copies,
        public array $unknownFolders,
        public array $moves,
        public StorageCanData $can,
        public ?CarbonInterface $addedAt,
        public ?CarbonInterface $measuredAt,
        public ?string $serial,
        public ?string $uuid,
        /** Why it can't be disconnected or removed now; null when it can. */
        public ?string $removeBlocked,
        /** The last speed test failed. */
        public bool $testFailed,
        public ?StorageAddressChangeData $addressChange,
        /** Servers that could use this network storage too. */
        public array $connectable,
        /** On its way to another server, or just arrived there. */
        public ?HandoverData $handover = null,
        public bool $canMoveServer = false,
        public array $takeovers = [],
        /** Data of deleted services that is still on it. */
        public array $retired = [],
    ) {}
}
