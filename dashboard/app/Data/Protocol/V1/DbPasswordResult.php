<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Databases\PasswordRefusal;
use Spatie\LaravelData\Data;

/**
 * TaskCompletion `dbPassword` of a `db_password` task (protocol
 * DbPasswordResult, D180), also with a failed task that carries a refusal.
 */
final class DbPasswordResult extends Data
{
    public function __construct(
        public bool $otherValid,
        public ?PasswordRefusal $refusal = null,
    ) {}
}
