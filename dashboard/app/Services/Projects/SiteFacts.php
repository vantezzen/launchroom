<?php

declare(strict_types=1);

namespace App\Services\Projects;

use App\Support\Images\IconImage;
use App\Support\Images\PreviewImage;

/**
 * What one look at a site's home page found (FaviconFetcher::site): its
 * icon, title and share image, each null when missing or refused.
 */
final readonly class SiteFacts
{
    public function __construct(
        public ?IconImage $icon = null,
        public ?string $iconUrl = null,
        public ?string $title = null,
        public ?PreviewImage $shareImage = null,
        public ?string $finalUrl = null,
    ) {}
}
