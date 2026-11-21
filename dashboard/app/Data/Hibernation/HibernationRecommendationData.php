<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use Spatie\LaravelData\Data;

/**
 * "web had 12 requests in the last 7 days. Hibernation would free about
 * 180 MB." (docs/24 §13.6).
 */
final class HibernationRecommendationData extends Data
{
    public function __construct(
        public string $text,
        public int $requests,
        public int $freedMb,
    ) {}
}
