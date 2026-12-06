<?php

declare(strict_types=1);

namespace App\Data\Security;

use Spatie\LaravelData\Data;

/**
 * Settings → Build → Security updates (D140): fixable vulnerabilities are
 * patched at build time, or not.
 */
final class SetSecurityUpdatesData extends Data
{
    public function __construct(
        public bool $enabled,
    ) {}
}
