<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

trait ProfileValidationRules
{
    /**
     * @return array<string, array<int, ValidationRule|Closure|array<mixed>|string>>
     */
    protected static function profileRules(?int $userId = null): array
    {
        return [
            'name' => self::nameRules(),
            'email' => self::emailRules($userId),
        ];
    }

    /**
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected static function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Unique like sign-in compares: case-insensitively (docs/09 R10). A
     * pending change of another account doesn't count; confirming it checks
     * again.
     *
     * @return array<int, Closure|string>
     */
    protected static function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            static function (string $attribute, mixed $value, Closure $fail) use ($userId): void {
                $taken = is_string($value) && User::query()
                    ->withEmail($value)
                    ->when($userId !== null, fn ($query) => $query->whereKeyNot($userId))
                    ->exists();

                if ($taken) {
                    $fail(__('validation.unique', ['attribute' => $attribute]));
                }
            },
        ];
    }
}
