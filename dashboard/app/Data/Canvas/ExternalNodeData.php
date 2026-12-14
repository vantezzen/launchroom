<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Data\External\ExternalCheckData;
use App\Data\Services\ExternalSource;
use App\Support\External\ExternalCatalog;
use Spatie\LaravelData\Data;

/**
 * An external service on the canvas (D159): its preset's mark and where
 * it is, "At Postmark" or "At db.example.com". Never a value.
 */
final class ExternalNodeData extends Data
{
    public function __construct(
        /** The preset id (D162). */
        public string $preset,
        public string $label,
        public string $logo,
    ) {}

    public static function of(ExternalSource $source, ?ExternalCheckData $check): self
    {
        $preset = ExternalCatalog::find($source->preset);
        $label = match (true) {
            $preset?->isProvider() === true => 'At '.$preset->label(),
            $check?->host !== null => 'At '.$check->host,
            default => $source->label(),
        };

        return new self($source->preset, $label, $preset?->logo() ?? 'cloud');
    }
}
