<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use App\Support\Variables\VariableKey;
use Spatie\LaravelData\Data;

/**
 * "Save and deploy" for the required secrets a deployment stopped for
 * (D118): name => value. Values never leave this object in a log or an
 * error page.
 */
final class ProvideSecretsData extends Data
{
    /**
     * @param  array<string, string>  $values
     */
    public function __construct(
        public array $values,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'values' => ['required', 'array', 'min:1', 'max:16'],
            'values.*' => ['required', 'string', 'max:'.VariableKey::MAX_VALUE_BYTES],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['values' => array_fill_keys(array_keys($this->values), '[redacted]')];
    }
}
