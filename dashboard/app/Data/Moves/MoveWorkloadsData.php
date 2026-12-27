<?php

declare(strict_types=1);

namespace App\Data\Moves;

use App\Data\Storage\StorageStepInput;
use Spatie\LaravelData\Data;

/**
 * Move the control plane's apps and data to the new server, optionally
 * backing up stateful services first.
 */
final class MoveWorkloadsData extends Data
{
    public function __construct(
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
