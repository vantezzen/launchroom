<?php

declare(strict_types=1);

namespace App\Data\Services;

use Spatie\LaravelData\Data;

/**
 * One key of a key/values external service (D159): its name and whether
 * its values are secrets. The values themselves are variables of the
 * service, per environment.
 */
final class ExternalKey extends Data
{
    public function __construct(
        public string $key,
        public bool $secret = true,
    ) {}
}
