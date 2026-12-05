<?php

declare(strict_types=1);

namespace App\Data\Blueprints;

use Spatie\LaravelData\Data;

/**
 * A custom domain to add to a service (docs/17 §1): optionally redirecting
 * to another of its domains (`redirectTo`), or with `www.<hostname>`
 * redirecting to it (`www`, D126). Applied through AddDomain.
 */
final class BlueprintDomain extends Data
{
    public function __construct(
        public string $hostname,
        public ?string $redirectTo = null,
        public bool $www = false,
    ) {}
}
