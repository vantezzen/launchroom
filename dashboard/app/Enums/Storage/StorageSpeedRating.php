<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * How well databases run on a storage (D170, App\Support\Storage\StorageSpeed).
 */
enum StorageSpeedRating: string
{
    case Slow = 'slow';
    case Fine = 'fine';
    case Fast = 'fast';

    /** Higher is faster. */
    public function rank(): int
    {
        return match ($this) {
            self::Slow => 1,
            self::Fine => 2,
            self::Fast => 3,
        };
    }
}
