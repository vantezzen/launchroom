<?php

declare(strict_types=1);

namespace App\Data\Api;

use Spatie\LaravelData\Data;

/**
 * A redeploy, optionally without cache (D132): `noCache` builds again even
 * when an image of the same commit exists, without BuildKit's layer cache.
 * The body is optional; the dashboard's deployment menu sends the same.
 */
final class RedeployInput extends Data
{
    public function __construct(
        public bool $noCache = false,
    ) {}
}
