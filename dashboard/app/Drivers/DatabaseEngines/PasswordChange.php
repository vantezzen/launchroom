<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Enums\Databases\PasswordChangeMode;

/**
 * How an engine takes another password (D180, docs/14 §20).
 */
final readonly class PasswordChange
{
    public function __construct(
        /** The variable that holds the password; the others refer to it. */
        public string $key,
        public PasswordChangeMode $mode,
    ) {}
}
