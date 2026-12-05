<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\ImportPlan;

/**
 * The planner's answer: the value-free plan and the vault it refers to
 * (the input vault plus the values the planner derived, such as a
 * connection URL with another database in its path).
 */
final readonly class PlanResult
{
    public function __construct(
        public ImportPlan $plan,
        public SealedValues $values,
    ) {}
}
