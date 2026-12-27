<?php

declare(strict_types=1);

namespace App\Data\Databases;

use Spatie\LaravelData\Data;

/** One table on a database's Maintenance page (D169). */
final class DatabaseTableData extends Data
{
    public function __construct(
        public string $schema,
        public string $name,
        public int $totalBytes,
        public int $indexBytes,
        public int $liveRows,
        public int $deadRows,
        /** Estimated space a rewrite gives back; null without statistics. */
        public ?int $reclaimableBytes,
        /** Free space "Free up disk space" needs. */
        public int $fullNeedsBytes,
        /** Whether that fits in the free space measured with the table; null when unknown. */
        public ?bool $fits,
        public ?string $vacuumedAt,
    ) {}
}
