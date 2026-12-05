<?php

declare(strict_types=1);

namespace App\Data\Traces;

use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * `GET /trace`: `t` the pasted `X-Launchroom-Ray` value or header line
 * (docs/23 §6; length and shape are App\Support\Traces\TraceCodec's to
 * judge, so every unreadable value gets the same answer), or `url` and an
 * optional `at` for "Find a recent request" (App\Queries\Traces\FindRecentRequest).
 */
final class TraceQueryData extends Data
{
    public function __construct(
        public ?string $t = null,
        #[Max(2048)]
        public ?string $url = null,
        #[Date]
        public ?string $at = null,
    ) {}
}
