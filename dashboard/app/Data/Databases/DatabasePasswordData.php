<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Enums\Databases\PasswordChangeMode;
use Spatie\LaravelData\Data;

/**
 * Changing the password of a managed database (D180): what it restarts and
 * the newest change. Never a password.
 */
final class DatabasePasswordData extends Data
{
    /**
     * @param  list<PasswordServiceData>  $restarts
     * @param  list<PastedPasswordData>  $pasted
     */
    public function __construct(
        public string $serviceName,
        public string $environmentName,
        public string $engineLabel,
        public string $key,
        public PasswordChangeMode $mode,
        /** The root password stays (MySQL, MariaDB). */
        public bool $keepsRoot,
        /** Why it can't be changed now, null when it can. */
        public ?string $unavailable,
        public array $restarts,
        public array $pasted,
        /** Open Temporary access to this database, which ends with the restart. */
        public int $openAccesses,
        public ?DatabasePasswordRunData $run,
    ) {}
}
