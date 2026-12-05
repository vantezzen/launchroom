<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A value of the planned blueprint that came from the source or the user,
 * held by ref (docs/25 §7). The blueprint carries '' in its place;
 * App\Support\Imports\PlanMaterializer puts the value in right before
 * ApplyBlueprint, so the plan never holds it.
 */
final class PlannedLiteral extends Data
{
    public const string VARIABLE = 'variable';

    public const string FILE = 'file';

    public function __construct(
        /** Blueprint service key; null: a shared variable. */
        public ?string $service,
        /** `variable` or `file`. */
        public string $kind,
        /** The variable's key or the file's path. */
        public string $name,
        public string $valueRef,
        /** Variables: the preview-targeted row. */
        public bool $previews = false,
    ) {}
}
