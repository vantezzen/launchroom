<?php

declare(strict_types=1);

namespace App\Data\Security;

use Spatie\LaravelData\Data;

/**
 * A firewall exception as listed in the service settings (docs/22 §9.6).
 */
final class WafExclusionData extends Data
{
    public function __construct(
        public string $id,
        /** Null: the content of POST requests to `path` isn't inspected (D190). */
        public ?int $rule,
        public string $message,
        public ?string $path,
        public ?string $target,
        public ?string $note,
        public ?string $addedBy,
        public string $addedAt,
        /** Brought by the template that created the service (D137). */
        public bool $fromTemplate = false,
    ) {}
}
