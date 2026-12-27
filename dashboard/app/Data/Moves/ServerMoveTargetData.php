<?php

declare(strict_types=1);

namespace App\Data\Moves;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * The move page's query: the target the plan is shown for, if picked.
 */
final class ServerMoveTargetData extends Data
{
    public function __construct(
        #[Max(40)]
        public ?string $target = null,
        /** @var list<string> volumes whose services stay for now (D170) */
        public array $later = [],
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return ['later' => ['array', 'max:500'], 'later.*' => ['string', 'max:40']];
    }
}
