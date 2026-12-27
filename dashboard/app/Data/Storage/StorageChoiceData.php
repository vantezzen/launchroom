<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** One storage a new service or volume can be put on (D170). The server comes with it. */
final class StorageChoiceData extends Data
{
    public function __construct(
        /** The storage's id, or `own` where a dialog offers a server's built-in disk too. */
        public string $id,
        public string $server,
        public StorageTargetData $target,
    ) {}
}
