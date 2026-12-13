<?php

declare(strict_types=1);

namespace App\Data\Databases;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * POST …/upgrade/rollback (D148): `confirmation` is the service's slug.
 */
final class RollBackDatabaseUpgradeInput extends Data
{
    public function __construct(
        #[Max(63)]
        public string $confirmation,
    ) {}
}
