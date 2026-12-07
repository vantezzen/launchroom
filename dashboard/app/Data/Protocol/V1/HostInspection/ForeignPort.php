<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** A port a foreign container publishes on the server. */
final class ForeignPort extends Data
{
    public function __construct(
        #[Between(1, 65535)]
        public int $containerPort,
        #[In(['tcp', 'udp', 'sctp'])]
        public string $protocol,
        #[Max(64)]
        public ?string $hostIp = null,
        #[Between(0, 65535)]
        public int $hostPort = 0,
    ) {}
}
