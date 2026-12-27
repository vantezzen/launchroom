<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Backups\FileDetailsMissing;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * What happened to the extended attributes of a volume's files in a backup,
 * restore, check, export or import (docs/14 §9.12).
 */
final class FileDetails extends Data
{
    public function __construct(
        /** Files and folders whose details were kept. */
        #[Min(0)]
        public int $files,
        /** Files whose details weren't: changed meanwhile, or the disk can't hold them. */
        #[Min(0)]
        public int|Optional $skipped = new Optional,
        /** No details were kept at all, and why. */
        public FileDetailsMissing|Optional $missing = new Optional,
    ) {}

    public static function missing(self|Optional|null $details): ?FileDetailsMissing
    {
        return $details instanceof self && $details->missing instanceof FileDetailsMissing ? $details->missing : null;
    }
}
