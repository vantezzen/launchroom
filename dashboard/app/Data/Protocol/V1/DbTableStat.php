<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Sessions\SessionCommandData;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * One table's size and what cleaning it would give (protocol DbTableStat).
 */
final class DbTableStat extends Data
{
    public function __construct(
        #[Regex(SessionCommandData::IDENTIFIER)]
        public string $schema,
        #[Regex(SessionCommandData::IDENTIFIER)]
        public string $name,
        /** With its indexes and large values. */
        #[Min(0)]
        public int $totalBytes,
        #[Min(0)]
        public int $indexBytes,
        #[Min(0)]
        public int $liveRows,
        #[Min(0)]
        public int $deadRows,
        /** The free space a rewrite asks for. */
        #[Min(0)]
        public int $fullNeedsBytes,
        /** Estimated; null without statistics. */
        #[Min(0)]
        public ?int $reclaimableBytes = null,
        #[Regex(Report::TIME_PATTERN)]
        public ?string $vacuumedAt = null,
    ) {}
}
