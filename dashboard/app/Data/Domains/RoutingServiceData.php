<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Data;

/**
 * A service a path rule can send requests to (same environment, serves web traffic).
 */
final class RoutingServiceData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
