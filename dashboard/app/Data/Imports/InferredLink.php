<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\LinkKind;
use Spatie\LaravelData\Data;

/**
 * One source item using another (docs/25 §3.3), with the evidence shown in
 * Review ("DATABASE_URL in api points at postgres-main"). `database` is the
 * logical database on the target it uses, when there is one.
 */
final class InferredLink extends Data
{
    public function __construct(
        public string $from,
        public string $to,
        public LinkKind $kind,
        public string $evidence,
        public ?string $variable = null,
        public ?string $database = null,
    ) {}
}
