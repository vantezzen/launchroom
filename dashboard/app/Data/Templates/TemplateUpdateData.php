<?php

declare(strict_types=1);

namespace App\Data\Templates;

use Spatie\LaravelData\Data;

/**
 * "Check for updates" on a URL template (D136): whether the file at its
 * address changed, what changes, and whether the new version passes the
 * checks. Applying it is a separate request that names `sha256`, so what is
 * applied is exactly what was shown.
 */
final class TemplateUpdateData extends Data
{
    /**
     * @param  list<TemplateChangeData>  $changes
     */
    public function __construct(
        public bool $changed,
        public array $changes = [],
        public ?TemplateCheckData $check = null,
        public ?string $sha256 = null,
        public ?string $error = null,
    ) {}
}
