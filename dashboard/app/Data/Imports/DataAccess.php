<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\DataUnlock;
use Spatie\LaravelData\Data;

/**
 * How a database's data can be read from outside the source (docs/25 §4.1).
 */
final class DataAccess extends Data
{
    /**
     * @param  list<SourceBackupFile>  $backups  newest first
     */
    public function __construct(
        /** Vault ref of a connection URL a launchroom server can dump from, with credentials. */
        public ?string $url = null,
        /** The URL's address is reachable from the internet now. */
        public bool $public = false,
        /** What the user does at the source to make it reachable. */
        public ?DataUnlock $unlock = null,
        public array $backups = [],
    ) {}
}
