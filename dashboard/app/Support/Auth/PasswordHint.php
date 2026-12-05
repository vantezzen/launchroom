<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Illuminate\Validation\Rules\Password;

/**
 * The password rule as one line under a new-password field ("At least 12
 * characters, with upper and lower case letters, a number and a symbol."),
 * built from the same rule the server validates with, so the hint and the
 * check never disagree.
 */
final class PasswordHint
{
    public static function for(?Password $rule = null): string
    {
        $applied = ($rule ?? Password::defaults())->appliedRules();
        $min = is_int($applied['min']) ? $applied['min'] : 8;

        $parts = array_values(array_filter([
            $applied['mixedCase'] === true ? 'upper and lower case letters' : ($applied['letters'] === true ? 'a letter' : null),
            $applied['numbers'] === true ? 'a number' : null,
            $applied['symbols'] === true ? 'a symbol' : null,
        ]));

        $with = match (count($parts)) {
            0 => '',
            1 => ', with '.$parts[0],
            default => ', with '.implode(', ', array_slice($parts, 0, -1)).' and '.$parts[count($parts) - 1],
        };

        return "At least {$min} characters{$with}.";
    }
}
