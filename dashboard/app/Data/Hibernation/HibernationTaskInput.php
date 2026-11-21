<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use Spatie\LaravelData\Data;

/**
 * Wake now (docs/24 §2.4); `force` is "Wake anyway" after a wake was refused for memory.
 */
final class HibernationTaskInput extends Data
{
    public function __construct(
        public bool $force = false,
    ) {}
}
