<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;

/**
 * A picture of a live deployment's home page (protocol ScreenshotSpec,
 * D166, docs/03 §13.10, docs/09 R63). Pinned to one server, one attempt;
 * the result is TaskCompletion.screenshot. `url` is `https://<hostname>/`
 * of one of the deployment's domains; `image` the pinned browser.
 */
final class ScreenshotSpec extends TaskSpec
{
    public function __construct(
        #[Max(262), Regex('/^https:\/\/[a-z0-9.-]+\/$/D')]
        public string $url,
        #[Regex(Grammar::IMAGE_REF)]
        public string $image,
        public ScreenshotViewport $viewport,
        #[Between(1000, 10000)]
        public int $waitMs,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::Screenshot;
    }

    public function requiredFeatures(): array
    {
        return [DaemonFeature::Screenshot];
    }
}
