<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a site preview shows (D166, docs/08 §13), best first: a capture of
 * the page, the page's og:image, or only its icon and title.
 */
enum SitePreviewSource: string
{
    case Capture = 'capture';
    case OgImage = 'og_image';
    case Icon = 'icon';
}
