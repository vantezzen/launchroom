<?php

declare(strict_types=1);

namespace App\Data\Broadcasts;

use Spatie\LaravelData\Data;

/** `storage.updated`: ids only, the page reloads its props. `storageId` null: a server's found disks or built-in disk. */
final class StorageUpdatedData extends Data
{
    public function __construct(
        public string $teamId,
        public ?string $storageId,
    ) {}
}
