<?php

declare(strict_types=1);

namespace App\Data\Moves;

use App\Data\Servers\DeviceData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A server a disk or a service could move to (D170). */
#[TypeScript]
final class HandoverTargetData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        /** Why it can't be picked. */
        public ?string $reason,
        public DeviceData $device,
    ) {}
}
