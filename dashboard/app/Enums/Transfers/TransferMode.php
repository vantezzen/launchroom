<?php

declare(strict_types=1);

namespace App\Enums\Transfers;

/**
 * Whether a transfer is stored as a whole before it is read (`staged`), or
 * passes through in order while the other server reads it (`stream`, D170).
 */
enum TransferMode: string
{
    case Staged = 'staged';
    case Stream = 'stream';
}
