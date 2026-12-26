<?php

declare(strict_types=1);

namespace App\Data\SitePreviews;

use Spatie\LaravelData\Data;

/**
 * Settings → System → Site previews: on or off (D166).
 */
final class SitePreviewsSettingInput extends Data
{
    public function __construct(
        public bool $enabled,
    ) {}
}
