<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\UnknownCodeAsNull;
use App\Enums\Storage\VolumeCopyPass;
use App\Enums\Storage\VolumeCopyRefusal;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * TaskCompletion `volumeCopy` of a `volume_copy` task (D170), also with a
 * failed task that carries a refusal. A move switches to the copy only after
 * a succeeded final pass with `verified`.
 */
final class VolumeCopyResult extends Data
{
    public function __construct(
        public VolumeCopyPass $pass,
        #[Min(0)]
        public int $sourceBytes,
        #[Min(0)]
        public int $files,
        #[Min(0)]
        public int $copiedBytes,
        public bool $verified,
        #[Min(0)]
        public int $durationMs,
        #[UnknownCodeAsNull]
        public ?VolumeCopyRefusal $refusal = null,
        #[Min(0)]
        public ?int $neededBytes = null,
        #[Min(0)]
        public ?int $freeBytes = null,
    ) {}
}
