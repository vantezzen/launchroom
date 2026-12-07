<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * The files of one volume (docs/25 §4.4): no platform hands out volume
 * contents, so the volume is created empty and the volume_data question
 * offers an upload. When the old platform runs on the same server, its
 * volume can be copied there too (D142): `foreignVolume` names it and
 * `server` is the server's public id.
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
        public ?string $foreignVolume = null,
        public ?string $server = null,
    ) {}
}
