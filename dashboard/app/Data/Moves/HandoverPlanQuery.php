<?php

declare(strict_types=1);

namespace App\Data\Moves;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

final class HandoverPlanQuery extends Data
{
    public function __construct(
        #[Max(40)]
        public ?string $target = null,
    ) {}
}
