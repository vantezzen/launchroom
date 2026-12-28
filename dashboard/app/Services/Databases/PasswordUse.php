<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Models\ServiceInstance;

/**
 * A running service with a database's password in its variables (D180).
 */
final readonly class PasswordUse
{
    /**
     * @param  list<string>  $keys  the variables that carry it
     */
    public function __construct(
        public ServiceInstance $instance,
        public array $keys,
    ) {}
}
