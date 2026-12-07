<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * Report `ingress.standby.ports[]` (D141): one of the host's web ports.
 */
final class PublicPortStatus extends Data
{
    public function __construct(
        #[Min(1), Max(65535)]
        public int $port,
        public bool $free,
        /** The program listening on it (/proc comm), if found. */
        #[Max(64)]
        public string|Optional $process = new Optional,
    ) {}
}
