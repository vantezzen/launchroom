<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Enums\Transfers\CopyStepState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * One step of an upgrade as the run card shows it (D148).
 */
final class DatabaseUpgradeStepData extends Data
{
    public function __construct(
        #[LiteralTypeScriptType("'backup' | 'start' | 'hold' | 'copy' | 'switch' | 'restart'")]
        public string $key,
        public string $label,
        public CopyStepState $state,
        public ?string $detail = null,
    ) {}
}
