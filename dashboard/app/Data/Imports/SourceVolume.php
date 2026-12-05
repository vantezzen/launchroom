<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\SourceVolumeKind;
use Spatie\LaravelData\Data;

/**
 * A mount of a service at the source.
 */
final class SourceVolume extends Data
{
    public function __construct(
        public string $name,
        public string $mountPath,
        public SourceVolumeKind $kind = SourceVolumeKind::Volume,
        /** File mounts: vault ref of the file's content. */
        public ?string $content = null,
        public ?int $sizeBytes = null,
    ) {}
}
