<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Data;

/**
 * A "Redirect to URL" domain (D126, docs/05 §5): every request answers with
 * a redirect to `url` (301, or 308 which keeps the method), with the
 * request's path and query appended when `keepPath`. Validated by
 * App\Support\Ingress\RouteRules before it is stored; launchroomd checks
 * the same grammar (`redirectUrl`).
 */
final class DomainRedirectData extends Data
{
    public const array STATUSES = [301, 308];

    public function __construct(
        public string $url,
        public int $status = 301,
        public bool $keepPath = true,
    ) {}
}
