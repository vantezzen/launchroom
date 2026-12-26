<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * TaskCompletion `screenshot` of a `screenshot` task (D166, docs/03
 * §13.10): `captured` with a base64 WebP, or `failed`/`skipped` with a
 * reason. The picture is rebuilt by App\Support\Images\Webp before it is
 * stored; title and final URL are plain text, shown as text.
 */
final class ScreenshotResult extends Data
{
    public const array REASONS = ['small', 'busy', 'disk', 'unreachable', 'blocked', 'tls', 'http_status', 'timeout', 'browser'];

    public function __construct(
        #[In(['captured', 'failed', 'skipped'])]
        public string $outcome,
        #[Regex(Report::TIME_PATTERN)]
        public string $capturedAt,
        #[Min(0)]
        public int $durationMs,
        #[In(self::REASONS)]
        public ?string $reason = null,
        #[Between(100, 599)]
        public ?int $status = null,
        #[Max(1048576), Regex('/^[A-Za-z0-9+\/]+={0,2}$/D')]
        public ?string $image = null,
        #[Between(1, 3840)]
        public ?int $width = null,
        #[Between(1, 2400)]
        public ?int $height = null,
        #[Max(2048)]
        public ?string $finalUrl = null,
        #[Max(800)]
        public ?string $title = null,
    ) {}
}
