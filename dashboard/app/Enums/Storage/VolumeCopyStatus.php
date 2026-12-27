<?php

declare(strict_types=1);

namespace App\Enums\Storage;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * An old copy a move or restore left behind (D170). Only a person, or the
 * deletion of its service, requests its deletion; `requested` goes back to
 * `kept` when it is withdrawn while the disk is missing.
 */
enum VolumeCopyStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Kept = 'kept';
    case Requested = 'requested';
    case Deleted = 'deleted';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Kept => [self::Requested],
            self::Requested => [self::Deleted, self::Kept],
            self::Deleted => [],
        };
    }
}
