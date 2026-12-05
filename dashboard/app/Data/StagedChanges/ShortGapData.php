<?php

declare(strict_types=1);

namespace App\Data\StagedChanges;

use Spatie\LaravelData\Data;

/**
 * A staged service whose update fits on its server only when the running
 * copy stops first, a few seconds offline (docs/04 §8 "Short gap", D118).
 * The review sheet says so before Apply and offers "Apply with a short gap".
 */
final class ShortGapData extends Data
{
    public function __construct(
        public string $serviceId,
        public string $name,
        public string $serverName,
        /** The service's settings allow the gap without asking. */
        public bool $allowed,
    ) {}
}
