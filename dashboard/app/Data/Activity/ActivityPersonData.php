<?php

declare(strict_types=1);

namespace App\Data\Activity;

use Spatie\LaravelData\Data;

/**
 * A member in the activity feed's person filter (`mem_…`).
 */
final class ActivityPersonData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
