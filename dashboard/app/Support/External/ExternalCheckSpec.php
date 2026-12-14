<?php

declare(strict_types=1);

namespace App\Support\External;

/**
 * The read-only check of a preset (D162): a builtin (`ses`: SigV4
 * GetAccount, `smtp`: a login through the address guard) or one GET at a
 * fixed https URL with headers that may name variables, read through
 * ordered outcomes.
 */
final readonly class ExternalCheckSpec
{
    /**
     * @param  array<string, string>  $headers  name => value with `{VARIABLE}`s
     * @param  list<ExternalCheckOutcome>  $outcomes
     */
    public function __construct(
        public ?string $builtin = null,
        public ?string $url = null,
        public array $headers = [],
        public array $outcomes = [],
    ) {}
}
