<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** A network of a foreign container. */
final class ForeignNetwork extends Data
{
    /**
     * @param  list<string>|null  $subnets
     */
    public function __construct(
        #[Max(256)]
        public string $name,
        #[Max(64)]
        public string $driver,
        #[Max(16)]
        public ?string $scope = null,
        public ?array $subnets = null,
        #[Max(256)]
        public ?string $project = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'subnets' => ['sometimes', 'nullable', 'array', 'list', 'max:8'],
            'subnets.*' => ['string', 'max:64'],
        ];
    }
}
