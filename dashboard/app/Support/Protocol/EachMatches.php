<?php

declare(strict_types=1);

namespace App\Support\Protocol;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Every item of a list is a string of one grammar. The same check as
 * `list.*` => ['string', 'regex:…'], for long lists: Laravel would treat
 * each item as an attribute with rules of its own.
 */
final readonly class EachMatches implements ValidationRule
{
    public function __construct(
        private string $pattern,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_array($value) && ! array_all($value, fn (mixed $item): bool => is_string($item) && preg_match($this->pattern, $item) === 1)) {
            $fail('The :attribute field has an invalid item.');
        }
    }
}
