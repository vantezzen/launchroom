<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** A foreign container's mount: a volume by name, or a bind mount's host folder (`source`). */
final class ForeignMount extends Data
{
    public function __construct(
        #[Max(16)]
        public string $type,
        #[Max(1024)]
        public string $destination,
        #[Max(256)]
        public ?string $volume = null,
        #[Max(1024)]
        public ?string $source = null,
        public bool $readOnly = false,
    ) {}
}
