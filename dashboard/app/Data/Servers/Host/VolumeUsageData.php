<?php

declare(strict_types=1);

namespace App\Data\Servers\Host;

use Spatie\LaravelData\Data;

/**
 * One managed volume's size on the server; `retired`: no NodeState declares
 * it anymore; `name`: the old copy a move left behind, which shares the
 * volume's id (D170).
 */
final class VolumeUsageData extends Data
{
    public function __construct(
        public string $id,
        public int $sizeMb,
        public bool $retired = false,
        public ?string $name = null,
        /** The newest file in it, for volumes on a storage. */
        public ?string $lastChangedAt = null,
    ) {}
}
