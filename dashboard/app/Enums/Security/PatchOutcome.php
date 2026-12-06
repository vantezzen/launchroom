<?php

declare(strict_types=1);

namespace App\Enums\Security;

use App\Enums\StatusTone;

/**
 * What a build did with one security patch (D140, protocol PatchStatus):
 * `applied` (the build installs the fixed version, checked after the
 * install) or `skipped` (the build runs without it; PatchSkipReason says why).
 */
enum PatchOutcome: string
{
    case Applied = 'applied';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Applied => 'Updated',
            self::Skipped => 'Not updated',
        };
    }

    public function tone(): StatusTone
    {
        return match ($this) {
            self::Applied => StatusTone::Active,
            self::Skipped => StatusTone::Idle,
        };
    }
}
