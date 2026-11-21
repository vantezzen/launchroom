<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use Spatie\LaravelData\Data;

/**
 * A server's memory freed by hibernation (docs/24 §8.3, §13.5) and the
 * services that could hibernate (the recommendation, one line).
 */
final class ServerHibernationData extends Data
{
    /**
     * @param  list<HibernatingServiceData>  $services
     */
    public function __construct(
        public int $freedMb,
        public array $services,
        public ?string $recommendation = null,
        public ?string $recommendationHref = null,
    ) {}
}
