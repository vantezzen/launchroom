<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * One environment of a source project and what it becomes: production, a
 * launchroom persistent environment (lasting, like staging), or preview
 * settings (a pull request's).
 */
final class ImportSourceEnvironmentData extends Data
{
    public function __construct(
        public string $ref,
        public string $name,
        public bool $production,
        /** Becomes a launchroom persistent environment. */
        public bool $persistent,
        /** Short-lived: becomes preview settings, not a copy. */
        public bool $preview,
    ) {}
}
