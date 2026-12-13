<?php

declare(strict_types=1);

namespace App\Data\Servers;

use Spatie\LaravelData\Data;

/**
 * A server named in the public entry notes (D151): id, name and page.
 */
final class PublicEntryServerData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $url,
        /** A machine at home by its device (tower, mini PC, NAS…), so the copy can say "at home". */
        public bool $atHome = false,
    ) {}
}
