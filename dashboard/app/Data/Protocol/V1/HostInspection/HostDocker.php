<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** HostInspectionResult.docker: the server's Docker. */
final class HostDocker extends Data
{
    public function __construct(
        #[Max(64)]
        public string $version,
        #[In(['inactive', 'worker', 'manager'])]
        public string $swarm,
        public bool $rootless,
    ) {}
}
