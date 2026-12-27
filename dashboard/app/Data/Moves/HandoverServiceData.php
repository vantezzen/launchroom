<?php

declare(strict_types=1);

namespace App\Data\Moves;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One service that changes its server together with its data (D170). */
#[TypeScript]
final class HandoverServiceData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        /** Its picture, a key of ServiceGlyph. */
        public string $logo,
        /** "project / environment". */
        public string $scope,
        /** What happens to it, when that isn't plain: built again, stays stopped. */
        public ?string $note,
        public ?string $lastBackupAt,
    ) {}
}
