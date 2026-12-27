<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** One piece of a service's data in a move (D170). */
final class StorageMoveVolumeData extends Data
{
    public function __construct(
        public string $name,
        public string $from,
        public ?int $bytes,
        public ?int $copiedBytes,
        public ?int $totalBytes,
        public bool $done,
    ) {}
}
