<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\StatusTone;
use Spatie\LaravelData\Data;

/**
 * One row of the done screen (docs/25 §6.3): a result or a next step. The
 * screen is never greener than its worst row.
 */
final class ImportDoneRowData extends Data
{
    public function __construct(
        public StatusTone $tone,
        public string $title,
        public ?string $detail,
        public ?string $href,
    ) {}
}
