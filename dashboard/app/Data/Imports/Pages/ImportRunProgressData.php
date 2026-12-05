<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * The run page's hero numbers (docs/25 §6).
 */
final class ImportRunProgressData extends Data
{
    public function __construct(
        public int $projectsTotal,
        public int $projectsReady,
        public int $bytesExpected,
        public int $bytesCopied,
        /** Items that failed or were skipped. */
        public int $issues,
        /** The run continued after launchroom restarted ("Picked up where it stopped at 14:02"). */
        public ?string $resumedAt,
    ) {}
}
