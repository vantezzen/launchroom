<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** A folder in launchroom's place on a storage that no record knows (D170). Named, never touched. */
final class StorageUnknownFolderData extends Data
{
    public function __construct(
        public string $name,
        public ?int $bytes,
    ) {}
}
