<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(#[CurrentUser] User $user): array
    {
        $rules = $this->profileRules($user->id);

        // Changing the e-mail (the account's recovery channel) needs the
        // current password, so a stolen session can't take the account over
        // via "forgot password" (review L6). Compared in the stored form, so
        // a case-only edit is no change at all.
        if ($this->string('email')->toString() !== User::normalizeEmail($user->email)) {
            $rules['current_password'] = ['required', 'string', 'current_password'];
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => User::normalizeEmail($this->string('email')->toString())]);
        }
    }
}
