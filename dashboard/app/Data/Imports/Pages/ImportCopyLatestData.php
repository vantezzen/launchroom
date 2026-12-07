<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * Copy latest data for one database on the cutover page (docs/25 §6.5):
 * the copy runs again with replace once the user confirmed the old app is
 * stopped. `estimate` says how long it takes from the first copy's
 * measurement, `consequence` what happens meanwhile (D145).
 */
final class ImportCopyLatestData extends Data
{
    public function __construct(
        public string $itemId,
        public string $label,
        public bool $running,
        public ?string $copiedAt,
        public bool $canRun,
        /** Why it can't run now, one sentence. */
        public ?string $blocked,
        public ?string $estimate = null,
        public string $consequence = '',
    ) {}
}
