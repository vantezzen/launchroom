<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\SourceDatabaseEngine;
use Spatie\LaravelData\Data;

/**
 * A database at the source and whether launchroom can copy its data.
 */
final class ImportInventoryDatabaseData extends Data
{
    /**
     * @param  list<string>  $databases  logical databases on it
     */
    public function __construct(
        public string $ref,
        public string $name,
        public SourceDatabaseEngine $engine,
        public ?string $version,
        public array $databases,
        public ?int $sizeBytes,
        /** A launchroom server can connect to it from the internet now. */
        public bool $reachable,
        /** What to change at the source so launchroom can copy the data. */
        public ?DataUnlock $unlock,
        /** The source wrote dump files launchroom can copy from. */
        public bool $hasBackups,
    ) {}
}
