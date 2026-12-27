<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Models\Storage\Storage;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** PATCH storage/{storage} (D170). */
final class RenameStorageInput extends Data
{
    public function __construct(
        #[Max(Storage::NAME_LENGTH)]
        public string $name,
    ) {}
}
