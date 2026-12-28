<?php

declare(strict_types=1);

namespace App\Data\Databases;

use Spatie\LaravelData\Data;

/**
 * A variable that has a database's password as text (D180): launchroom
 * doesn't change it. Names only.
 */
final class PastedPasswordData extends Data
{
    public function __construct(
        public string $id,
        public string $key,
        /** Null: a shared variable. */
        public ?string $serviceName,
        public string $projectName,
    ) {}
}
