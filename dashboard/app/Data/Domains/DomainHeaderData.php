<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Data;

/**
 * One response header a domain sets (D127): name by the header grammar and
 * never on the deny-list, value without `{`/`}` or control characters
 * (App\Support\Ingress\RouteRules, mirrored by launchroomd).
 */
final class DomainHeaderData extends Data
{
    public function __construct(
        public string $name,
        /** Empty (null from a form, whose empty fields arrive as null) removes the header. */
        public ?string $value = '',
    ) {}
}
