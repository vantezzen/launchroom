<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\ReferencePart;
use Spatie\LaravelData\Data;

/**
 * One placeholder of a variable's template (docs/25 §3.3): what it reads
 * (`part`) from which source item (`target`, a service or database ref; null
 * with `shared` false: the variable's own service), or a shared variable
 * (`shared`, by `key`). The reader names the part; the planner never parses
 * platform syntax.
 */
final class SourceVariableReference extends Data
{
    public function __construct(
        /** The exact text in the template, e.g. `${{Postgres.DATABASE_URL}}`. */
        public string $placeholder,
        public ReferencePart $part,
        /** The source key it reads (shared variables and ReferencePart::Value). */
        public string $key,
        public ?string $target = null,
        public bool $shared = false,
    ) {}
}
