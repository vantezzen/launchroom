<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A value one service of a template gets from the source (docs/25 §2.4).
 * Either `variable` (a source value by vault ref, or unreadable) or
 * `expression`: launchroom references written with the template's own
 * service keys (`${{kong.PUBLIC_URL}}/auth/v1/callback`), renamed with the
 * services. Neither ever holds a value in the inventory.
 */
final class SourceTemplateVariable extends Data
{
    public function __construct(
        /** The service's key in the template (`auth`, `kong`). */
        public string $service,
        public SourceVariable $variable,
        /** Only references and text (no source value): stored in the blueprint as it is. */
        public ?string $expression = null,
    ) {}
}
