<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Data\Protocol\V1\SchedulerFact;
use Spatie\LaravelData\Data;

/**
 * In-process schedulers the latest build found (docs/24 §3.3) and whether
 * someone confirmed "Hibernate anyway, the scheduled jobs can wait".
 */
final class SchedulerCheckData extends Data
{
    /**
     * @param  list<SchedulerFact>  $libraries
     */
    public function __construct(
        public array $libraries,
        public string $text,
        public bool $acknowledged,
        public ?string $acknowledgedBy = null,
    ) {}
}
