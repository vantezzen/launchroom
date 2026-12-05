<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * The files of one volume (docs/25 §4.4): no platform hands out volume
 * contents, so the volume is created empty and the volume_data question
 * offers an upload.
 */
final class PlannedVolumeItem extends Data
{
    public function __construct(
        public string $key,
        public string $project,
        public string $service,
        public string $source,
        public string $mountPath,
        public string $question,
        public ?int $expectedBytes = null,
    ) {}
}
