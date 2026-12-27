<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** Props of `pages/storage/index` (D170). */
final class StorageIndexPageData extends Data
{
    /**
     * @param  list<StorageData>  $storages
     * @param  list<StorageHostData>  $servers
     * @param  list<StorageMoveData>  $moves
     */
    public function __construct(
        public string $teamId,
        public array $storages,
        public array $servers,
        public array $moves,
        public StorageCanData $can,
    ) {}
}
