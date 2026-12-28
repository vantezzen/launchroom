<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * The names New project is about to create, for the free addresses they get.
 */
final class AddressPredictionInput extends Data
{
    /**
     * @param  list<string>  $services
     */
    public function __construct(
        #[Min(1), Max(100)]
        public string $name,
        public array $services,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'services' => ['required', 'array', 'list', 'min:1', 'max:12'],
            'services.*' => ['required', 'string', 'max:63'],
        ];
    }
}
