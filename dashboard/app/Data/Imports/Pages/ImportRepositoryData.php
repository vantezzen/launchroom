<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * A repository the team's git connections reach, offered when the plan asks
 * which repository an app builds from (`pick_repository`).
 */
final class ImportRepositoryData extends Data
{
    public function __construct(
        /** `ghr_` or `gir_` public id. */
        public string $id,
        /** "owner/name". */
        public string $name,
    ) {}
}
