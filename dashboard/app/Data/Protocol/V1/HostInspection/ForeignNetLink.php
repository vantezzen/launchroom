<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\IPv4;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** A foreign container's address and aliases on one network. */
final class ForeignNetLink extends Data
{
    /**
     * @param  list<string>|null  $aliases
     */
    public function __construct(
        #[Max(256)]
        public string $network,
        #[IPv4]
        public ?string $ipv4 = null,
        public ?array $aliases = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'aliases' => ['sometimes', 'nullable', 'array', 'list', 'max:16'],
            'aliases.*' => ['string', 'max:256'],
        ];
    }
}
