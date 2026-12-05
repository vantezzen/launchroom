<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Data;

/**
 * A path rule of a domain (D127): requests under `prefix` go to another
 * service of the same environment (`service`: its `svc_` public id), with
 * the prefix removed first when `strip`. Longest prefix first.
 */
final class DomainPathData extends Data
{
    public function __construct(
        public string $prefix,
        public string $service,
        public bool $strip = false,
    ) {}
}
