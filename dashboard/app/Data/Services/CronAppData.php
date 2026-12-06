<?php

declare(strict_types=1);

namespace App\Data\Services;

use Spatie\LaravelData\Data;

/**
 * What a cron's Schedule settings know about its app for "Request a path"
 * (D139): its name and service id (for the variable a cron sends as
 * `Authorization: Bearer ${CRON_SECRET}`), and whether the cron already
 * sees CRON_SECRET (its own, inherited from the app, or shared).
 */
final class CronAppData extends Data
{
    public function __construct(
        public string $name,
        public string $serviceId,
        public bool $hasCronSecret,
    ) {}
}
