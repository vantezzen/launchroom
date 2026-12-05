<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A login of a source database. The password is a vault ref; it is only
 * compared (credential matching) and used for the copy, never reused by
 * launchroom (the managed database keeps generated credentials).
 */
final class SourceDatabaseUser extends Data
{
    public function __construct(
        public string $name,
        public ?string $password = null,
    ) {}
}
