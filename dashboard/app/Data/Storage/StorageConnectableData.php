<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** A server that could use a network storage too (D170), with why it can't now. */
final class StorageConnectableData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $reason,
    ) {}
}
