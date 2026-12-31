<?php

declare(strict_types=1);

namespace App\Support\Validation;

use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;

/**
 * Laravel's validator, which reads an attribute's rules once. Laravel parses
 * all of them again each time it asks whether an attribute has a rule
 * (`nullable`, `sometimes`, `bail`: several times per rule), which was a
 * third of validating a server's report. The answers are the same.
 */
final class QuickValidator extends Validator
{
    /** @var array<array-key, array{rules: array<array-key, mixed>, parsed: list<array<array-key, mixed>>}> */
    private array $parsedRules = [];

    /**
     * @param  string  $attribute
     * @param  string|list<string>  $rules
     * @return array<array-key, mixed>|null the rule's name (or object) and its parameters
     */
    #[\Override]
    protected function getRule($attribute, $rules): ?array
    {
        $own = $this->rules[$attribute] ?? null;

        if (! is_array($own)) {
            return null;
        }

        // Compared, not cleared: rules can change while validating (`exclude`, `sometimes()`).
        if (($this->parsedRules[$attribute]['rules'] ?? null) !== $own) {
            $parsed = [];

            /** @var array<array-key, mixed>|string $rule */
            foreach ($own as $rule) {
                $parsed[] = ValidationRuleParser::parse($rule);
            }

            $this->parsedRules[$attribute] = ['rules' => $own, 'parsed' => $parsed];
        }

        foreach ($this->parsedRules[$attribute]['parsed'] as $rule) {
            if (in_array($rule[0], (array) $rules)) {
                return $rule;
            }
        }

        return null;
    }
}
