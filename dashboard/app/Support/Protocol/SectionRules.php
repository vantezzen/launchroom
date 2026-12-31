<?php

declare(strict_types=1);

namespace App\Support\Protocol;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;

/**
 * The validation rules that can apply to a payload. A report has some 300
 * rules, most of them for optional sections it doesn't carry, and Laravel
 * works through each of them. Rules about something inside a section that is
 * absent check nothing, so they are left out; the section's own rule
 * always stays, and so does every rule about what the payload does contain.
 */
final class SectionRules
{
    /**
     * @param  array<string, list<string|ValidationRule>>  $rules  keyed by path, relative to $payload
     * @param  array<array-key, mixed>|null  $payload  null: every rule
     * @return array<string, list<string|ValidationRule>>
     */
    public static function for(array $rules, ?array $payload): array
    {
        if ($payload === null) {
            return $rules;
        }

        /** @var array<string, bool> $present */
        $present = [];

        return array_filter($rules, static function (array $rule, string $path) use ($payload, &$present): bool {
            $wildcard = strpos($path, '.*');
            $section = $wildcard === false ? substr($path, 0, (int) strrpos($path, '.')) : substr($path, 0, $wildcard);

            // Required whether or not its section is there.
            if ($section === '' || ($wildcard === false && (in_array('required', $rule, true) || in_array('present', $rule, true)))) {
                return true;
            }

            return $present[$section] ??= Arr::has($payload, $section);
        }, ARRAY_FILTER_USE_BOTH);
    }
}
