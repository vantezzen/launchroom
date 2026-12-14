<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Data;

/**
 * An outside service an app's `.env.example` names (D162): Stripe for
 * `STRIPE_SECRET_KEY`, found by ExternalMatcher on the names alone. The
 * import page offers it as an external service node the app connects to.
 */
final class InspectedExternalData extends Data
{
    /**
     * @param  list<string>  $keys  the `.env.example` keys that name it
     */
    public function __construct(
        public string $preset,
        public string $label,
        public string $logo,
        public array $keys,
    ) {}
}
