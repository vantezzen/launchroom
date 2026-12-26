<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Data;

/**
 * ScreenshotSpec.viewport: the browser window in CSS pixels and the device
 * scale factor (D166).
 */
final class ScreenshotViewport extends Data
{
    public function __construct(
        #[Between(320, 1920)]
        public int $width,
        #[Between(320, 1200)]
        public int $height,
        #[Between(1, 2)]
        public int $scale,
    ) {}
}
