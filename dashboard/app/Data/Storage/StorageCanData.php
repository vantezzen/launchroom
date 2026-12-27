<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** What the viewer may do on the Storage pages (D170). */
final class StorageCanData extends Data
{
    public function __construct(
        /** Add, test, rename, disconnect and remove storage, delete old copies. */
        public bool $manage,
        public bool $move,
    ) {}
}
