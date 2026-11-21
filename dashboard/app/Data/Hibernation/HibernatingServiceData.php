<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use Spatie\LaravelData\Data;

/**
 * One row of a server's "Hibernation frees about 1.2 GB" sheet (docs/24 §13.5).
 */
final class HibernatingServiceData extends Data
{
    public function __construct(
        /** The service, or "pr-42" for a whole preview. */
        public string $name,
        public string $project,
        public string $environment,
        public string $since,
        public int $freedMb,
        public string $href,
    ) {}
}
