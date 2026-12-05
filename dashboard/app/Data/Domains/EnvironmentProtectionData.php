<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Data;

/**
 * Who can open an environment's domains (D128): with `enabled`, only
 * members of the team (signed in through the dashboard, like a protected
 * preview's forward auth); requests under `exceptions` (path prefixes such
 * as `/api/webhooks`) pass without sign-in, for webhooks that can't log in.
 */
final class EnvironmentProtectionData extends Data
{
    /**
     * @param  list<string>  $exceptions
     */
    public function __construct(
        public bool $enabled = false,
        public array $exceptions = [],
    ) {}

    /**
     * The shape of a request; the grammar is checked by RouteRules::exceptions().
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['exceptions' => ['array', 'list', 'max:64'], 'exceptions.*' => ['string', 'max:128']];
    }
}
