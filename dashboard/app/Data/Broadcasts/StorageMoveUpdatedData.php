<?php

declare(strict_types=1);

namespace App\Data\Broadcasts;

use Spatie\LaravelData\Data;

/** `storage.move_updated`: ids only, the page reloads its props. */
final class StorageMoveUpdatedData extends Data
{
    public function __construct(
        public string $teamId,
        public string $moveId,
    ) {}
}
