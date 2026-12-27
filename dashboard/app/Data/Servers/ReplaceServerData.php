<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Data\Storage\StorageStepInput;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * Replace a dead server (docs/14 §5.3): the replacement and the stateful
 * service instances to restore from their latest backups.
 */
final class ReplaceServerData extends Data
{
    /**
     * @param  list<string>  $restore
     * @param  array<string, string>  $places  where each volume goes (D170)
     */
    public function __construct(
        #[Max(40)]
        public string $replacement,
        public array $restore = [],
        public array $places = [],
        public bool $confirmed = false,
        /** The old server is off, or the disks that come along are detached from it. */
        public bool $sourceOff = false,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'restore' => ['array', 'max:500'],
            'restore.*' => ['string', 'max:40'],
            'places' => ['array', 'max:500'],
            'places.*' => ['string', 'max:40', 'regex:'.StorageStepInput::CHOICE],
        ];
    }
}
