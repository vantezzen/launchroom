<?php

declare(strict_types=1);

namespace App\Data\Templates;

use Spatie\LaravelData\Data;

/**
 * One image a team's own template runs (D136): shown before anything is
 * created, because the template's author picked it, not launchroom.
 */
final class TemplateImageData extends Data
{
    public function __construct(
        /** The service's name in the template (`x-launchroom.name`, else its key). */
        public string $service,
        public string $image,
        /** Pinned by digest (`@sha256:…`): every project gets the same build. */
        public bool $pinned,
    ) {}
}
