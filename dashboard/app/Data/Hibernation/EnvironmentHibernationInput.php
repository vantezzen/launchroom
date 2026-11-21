<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use Spatie\LaravelData\Data;

/**
 * A preview's Settings → Hibernation (docs/24 §2.2): the project's default or off.
 */
final class EnvironmentHibernationInput extends Data
{
    public function __construct(
        public bool $off,
    ) {}
}
