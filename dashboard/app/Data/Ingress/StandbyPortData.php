<?php

declare(strict_types=1);

namespace App\Data\Ingress;

use Spatie\LaravelData\Data;

/**
 * One of the host's web ports as a standby edge last reported it
 * (Report.ingress.standby.ports, D141): free, or the program holding it.
 */
final class StandbyPortData extends Data
{
    public function __construct(
        public int $port,
        public bool $free,
        public ?string $process = null,
    ) {}
}
