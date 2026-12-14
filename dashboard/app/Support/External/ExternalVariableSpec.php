<?php

declare(strict_types=1);

namespace App\Support\External;

/**
 * One variable of an external service preset (D162): what people fill per
 * environment, stored as a variable of the service under `key`, and the
 * other names frameworks read it by.
 */
final readonly class ExternalVariableSpec
{
    /**
     * @param  array<string, string>  $choices  value => label (a region's host); empty: free text
     * @param  list<string>  $aliases  more names the Provider names style injects
     * @param  list<string>|null  $laravel  the names the Laravel style injects; null: the key itself
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $secret = true,
        public bool $required = true,
        public ?string $placeholder = null,
        public ?string $hint = null,
        public ?string $pattern = null,
        public ?string $patternMessage = null,
        public array $choices = [],
        public array $aliases = [],
        public ?array $laravel = null,
    ) {}

    /**
     * Every name this variable is known by: what the matcher maps to it.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_values(array_unique([$this->key, ...$this->aliases, ...($this->laravel ?? [])]));
    }

    /** SMTP_* variables of an email preset are covered by the SMTP rows. */
    public function isSmtp(): bool
    {
        return str_starts_with($this->key, 'SMTP_');
    }
}
