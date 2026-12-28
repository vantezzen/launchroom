<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Enums\Databases\PasswordRestartState;
use Spatie\LaravelData\Data;

/**
 * A service that restarts when a database's password changes (D180).
 */
final class PasswordServiceData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        /** Set for a preview that uses this database. */
        public ?string $environmentName,
        public PasswordRestartState $state,
    ) {}
}
