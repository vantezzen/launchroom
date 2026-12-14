<?php

declare(strict_types=1);

namespace App\Data\External;

use Spatie\LaravelData\Data;

/**
 * The values of an external service in one environment (D159), field key
 * => value. A secret field left empty keeps its stored value. Never
 * serialized back: the settings page shows only which secrets are set.
 */
final class ExternalValuesInput extends Data
{
    /**
     * @param  array<string, string|null>  $values
     */
    public function __construct(
        public array $values = [],
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'values' => ['array', 'max:32'],
            'values.*' => ['nullable', 'string', 'max:4096'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function clean(): array
    {
        $out = [];

        foreach ($this->values as $key => $value) {
            if (preg_match('/^[A-Z_][A-Z0-9_]{0,127}$/D', $key) === 1) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }
}
