<?php

declare(strict_types=1);

namespace App\Data\Variables;

use Spatie\LaravelData\Data;

/**
 * A database of the environment that a service could connect to (the
 * Variables page's "Trying to connect a database?" row, U32).
 */
final class ConnectableDatabaseData extends Data
{
    public function __construct(
        /** The database service's public id. */
        public string $id,
        public string $name,
    ) {}
}
