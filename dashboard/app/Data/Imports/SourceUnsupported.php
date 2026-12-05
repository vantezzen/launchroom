<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\UnsupportedFeature;
use Spatie\LaravelData\Data;

/**
 * Something the source service uses that launchroom doesn't import, with
 * one line of detail (no values).
 */
final class SourceUnsupported extends Data
{
    public function __construct(
        public UnsupportedFeature $kind,
        public string $detail,
    ) {}
}
