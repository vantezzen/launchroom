<?php

declare(strict_types=1);

namespace App\Data\Moves;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/** Moving a disk or a service on shared storage to another server (D170). */
final class StartStorageServerMoveData extends Data
{
    public function __construct(
        /** Public id of the server. */
        #[Max(40)]
        public string $target,
        /** The disk's name, typed. */
        #[Max(64)]
        public ?string $confirmation = null,
        public bool $backupFirst = false,
        /** The person said that the other server is turned off, or the disk detached from it. */
        public bool $sourceOff = false,
    ) {}
}
