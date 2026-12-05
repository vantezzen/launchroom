<?php

declare(strict_types=1);

namespace App\Data\Projects;

use App\Support\Variables\VariableKey;
use Closure;
use SensitiveParameter;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * A `.env.example` key filled in on the import page (U09a): created as a
 * variable of its app in production, secret when the switch says so. An
 * empty value is skipped (every input there is optional).
 */
final class ImportVariableData extends Data
{
    public function __construct(
        #[Max(255)]
        public string $key,
        /** Never flashed or logged (SensitiveInput, __debugInfo). */
        #[SensitiveParameter, Max(32768)]
        public ?string $value = null,
        public bool $secret = false,
    ) {}

    /**
     * @return array<string, list<string|Closure>>
     */
    public static function rules(): array
    {
        return ['key' => ['required', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! VariableKey::isValid($value)) {
                $fail('Variable names are letters, digits and underscores.');
            }
        }]];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['key' => $this->key, 'value' => '[redacted]', 'secret' => $this->secret];
    }
}
