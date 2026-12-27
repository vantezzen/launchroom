<?php

declare(strict_types=1);

namespace App\Data\Moves;

use App\Data\Storage\StorageStepInput;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * Start moving a server (docs/14 §13.2): the target and, typed, the source's
 * name.
 */
final class StartServerMoveData extends Data
{
    public function __construct(
        #[Max(40)]
        public string $target,
        #[Max(64)]
        public string $confirmation,
        public bool $backupFirst = false,
        /** @var array<string, string> where each volume goes (D170) */
        public array $places = [],
        public bool $confirmed = false,
        /** Agreed to move images that don't name their processors. */
        public bool $acceptImages = false,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'places' => ['array', 'max:500'],
            'places.*' => ['string', 'max:40', 'regex:'.StorageStepInput::CHOICE],
        ];
    }
}
