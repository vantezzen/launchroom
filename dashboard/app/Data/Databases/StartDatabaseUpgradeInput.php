<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Data\Services\DatabaseSource;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * POST …/upgrade (D148, docs/14 §15): upgrade the database to `version`, a
 * newer major version it is offered. `confirmation` is the service's slug.
 */
final class StartDatabaseUpgradeInput extends Data
{
    public function __construct(
        #[Regex(DatabaseSource::VERSION)]
        public string $version,
        #[Max(63)]
        public string $confirmation,
    ) {}
}
