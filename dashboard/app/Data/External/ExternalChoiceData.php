<?php

declare(strict_types=1);

namespace App\Data\External;

use Spatie\LaravelData\Data;

/**
 * One choice of a preset field that takes one of a few values (D162): a
 * region's SMTP host, PostHog's region.
 */
final class ExternalChoiceData extends Data
{
    public function __construct(
        public string $value,
        public string $label,
    ) {}
}
