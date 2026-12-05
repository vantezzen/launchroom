<?php

declare(strict_types=1);

namespace App\Data\Traces;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * A request the web firewall recorded for the searched address (docs/22
 * §6.5): when, what it decided and the request id, which the app got as
 * X-Request-Id, so its logs can be searched for it.
 */
final class TraceFindEventData extends Data
{
    public function __construct(
        /** ISO 8601 UTC with milliseconds. */
        public string $at,
        /** `blocked`, or `detected` (log mode: would have been blocked). */
        #[LiteralTypeScriptType("'blocked' | 'detected'")]
        public string $action,
        public string $method,
        /** The normalised path (ids as `:id`). */
        public string $path,
        public string $requestId,
        /** The service's logs around the request, searched for its id. */
        public string $logsHref,
    ) {}
}
