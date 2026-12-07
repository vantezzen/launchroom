<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** A foreign container's compose project (or swarm stack, `stack`). */
final class ForeignCompose extends Data
{
    /**
     * @param  list<string>|null  $dependsOn
     */
    public function __construct(
        #[Max(256)]
        public string $project,
        #[Max(256)]
        public ?string $service = null,
        public bool $oneoff = false,
        public ?array $dependsOn = null,
        public bool $stack = false,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'dependsOn' => ['sometimes', 'nullable', 'array', 'list', 'max:32'],
            'dependsOn.*' => ['string', 'max:256'],
        ];
    }
}
