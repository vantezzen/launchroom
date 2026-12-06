<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Enums\ServiceKind;
use Spatie\LaravelData\Data;

/**
 * A service of a planned project, with what changes on the way.
 */
final class ImportPlanServiceData extends Data
{
    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public string $key,
        public string $name,
        public ServiceKind $kind,
        /** Workers and crons: the app they are built with. */
        public ?string $parent,
        public array $notes,
    ) {}
}
