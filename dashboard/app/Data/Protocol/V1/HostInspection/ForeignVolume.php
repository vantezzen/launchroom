<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\HostInspection;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/** A volume launchroom didn't create. */
final class ForeignVolume extends Data
{
    /**
     * @param  list<string>|null  $usedBy
     */
    public function __construct(
        #[Max(256)]
        public string $name,
        #[Max(64)]
        public string $driver,
        /** From Docker's disk usage; -1: unknown. */
        #[Min(-1)]
        public int $sizeBytes,
        /** The volume has driver options (it may expose a host folder). */
        public bool $bindsHostPath = false,
        #[Max(256)]
        public ?string $project = null,
        public ?array $usedBy = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'usedBy' => ['sometimes', 'nullable', 'array', 'list', 'max:64'],
            'usedBy.*' => ['string', 'max:512'],
        ];
    }
}
