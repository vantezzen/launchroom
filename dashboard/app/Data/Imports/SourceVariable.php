<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * One variable at the source. `value` is a vault ref of the value the
 * source renders; `readable: false` is "the source doesn't hand it out"
 * (sealed, locked, secret), so there is no value. When the source keeps
 * references to other services (Railway's `${{Postgres.DATABASE_URL}}`),
 * `template` is a vault ref of the unrendered text and `references` say
 * what each placeholder in it reads.
 */
final class SourceVariable extends Data
{
    /**
     * @param  list<SourceVariableReference>  $references
     */
    public function __construct(
        public string $key,
        public ?string $value = null,
        public bool $readable = true,
        public bool $secret = false,
        public ?string $template = null,
        public array $references = [],
        /** Only for preview deployments at the source. */
        public bool $preview = false,
    ) {}
}
