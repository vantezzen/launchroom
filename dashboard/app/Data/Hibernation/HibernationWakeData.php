<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationOutcome;
use App\Enums\Hibernation\HibernationTrigger;
use Spatie\LaravelData\Data;

/**
 * A group's latest wake (Report.hibernation[].lastWake), stored on hibernation_groups.last_wake.
 */
final class HibernationWakeData extends Data
{
    public function __construct(
        public string $at,
        public HibernationTrigger $trigger,
        public ?HibernationOutcome $outcome = null,
        public ?int $readyMs = null,
    ) {}
}
