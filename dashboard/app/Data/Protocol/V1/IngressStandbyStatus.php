<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * Report `ingress.standby` (report.json IngressStandbyStatus, D141): the
 * standby edge's loopback ports and whether the host's 80 and 443 are free.
 */
final class IngressStandbyStatus extends Data
{
    /**
     * @param  list<PublicPortStatus>  $ports
     */
    public function __construct(
        #[Min(1), Max(65535)]
        public int $httpPort,
        #[Min(1), Max(65535)]
        public int $httpsPort,
        #[DataCollectionOf(PublicPortStatus::class), Max(2)]
        public array $ports = [],
    ) {}
}
