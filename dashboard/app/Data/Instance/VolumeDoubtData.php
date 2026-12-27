<?php

declare(strict_types=1);

namespace App\Data\Instance;

use Spatie\LaravelData\Data;

/** A service whose data a restored dashboard found in more than one place (D170). */
final class VolumeDoubtData extends Data
{
    /**
     * @param  non-empty-list<VolumeDoubtPlaceData>  $places  the one the records name first
     */
    public function __construct(
        /** The volume's id. */
        public string $volume,
        /** "<service> (<project> / <environment>)" */
        public string $name,
        /** Glyph key (App\Support\Canvas\ServiceGlyph), as on the canvas. */
        public string $logo,
        public string $mountPath,
        public array $places,
    ) {}
}
